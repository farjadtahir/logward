<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Support\ConfigReader;
use Logward\Transport\HttpDependencies;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;
use Logward\Transport\HttpSender;
use SensitiveParameter;

/**
 * Sends logs to Elasticsearch or OpenSearch through the bulk API,
 *
 *     POST {url}/{index}/_bulk
 *
 * Every line becomes a "create" action, which works for data streams (the
 * default "logs-laravel-default" matches Elasticsearch's built in logs
 * template) and for plain indices. The record's "timestamp" key is renamed
 * to "@timestamp", which data streams require, by rewriting the first few
 * bytes of the line; nothing is decoded on the way out.
 *
 * The bulk API answers 200 even when some documents fail, so the response
 * is checked item by item and only the failed lines are reported: a 429 or
 * 5xx on an item is retryable, any other error (a mapping conflict, for
 * example) is a refusal. filter_path keeps the response to the statuses.
 */
final class ElasticsearchDestination extends AbstractHttpDestination
{
    /** A "create" action; the index comes from the URL. */
    private const ACTION = '{"create":{}}';

    private const TIMESTAMP_KEY = '{"timestamp":';

    private const RESPONSE_FILTER = 'filter_path=errors,items.*.status,items.*.error.type,items.*.error.reason';

    /**
     * @param  array<string, string>  $headers  Authentication headers.
     */
    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        #[SensitiveParameter] private readonly array $headers,
        private readonly int $maxBytes,
        private readonly int $maxRecords,
    ) {
        parent::__construct($name, $sender, $options);
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(string $name, array $config, HttpDependencies $dependencies): self
    {
        $reader = new ConfigReader($config, "destinations.{$name}");
        $reader->onlyKeys([
            ...DestinationRegistry::COMMON_KEYS, ...HttpOptions::KEYS,
            'url', 'allow_http', 'index', 'pipeline', 'api_key', 'username', 'password',
            'max_batch_bytes', 'max_batch_records',
        ]);
        $options = HttpOptions::fromConfig($reader, compressByDefault: true);

        $base = rtrim($reader->string('url'), '/');
        $dependencies->hosts->assertAllowed($base, $reader->path('url'), $reader->bool('allow_http', false));

        $index = $reader->string('index', 'logs-laravel-default');

        // Elasticsearch's rules: lowercase, no special characters, not starting with -, _ or +.
        if (preg_match('/^[a-z0-9][a-z0-9._\-]{0,254}$/', $index) !== 1 || $index === '.' || $index === '..') {
            throw ConfigurationException::invalidValue($reader->path('index'), 'a lowercase index or data stream name', $index);
        }

        $query = self::RESPONSE_FILTER;
        $pipeline = $reader->nullableString('pipeline');

        if ($pipeline !== null) {
            $query .= '&pipeline='.rawurlencode($pipeline);
        }

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            "{$base}/{$index}/_bulk?{$query}",
            self::headers($reader),
            $reader->int('max_batch_bytes', 5_000_000, 1024),
            $reader->int('max_batch_records', 1000, 1),
        );
    }

    /**
     * Keep secrets out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'url' => $this->url, 'headers' => '[hidden]'];
    }

    /**
     * The bulk body for a batch: an action line and the document for each line.
     *
     * @param  list<string>  $lines
     */
    public static function body(array $lines): string
    {
        $body = '';

        foreach ($lines as $line) {
            $line = str_ends_with($line, "\n") ? $line : $line."\n";

            if (str_starts_with($line, self::TIMESTAMP_KEY)) {
                $document = '{"@timestamp":'.substr($line, strlen(self::TIMESTAMP_KEY));
            } else {
                // An encrypted line, or one from a custom formatter: stamp it now.
                $document = '{"@timestamp":"'.gmdate('Y-m-d\TH:i:s\Z').'",'.substr($line, 1);
            }

            $body .= self::ACTION."\n".$document;
        }

        return $body;
    }

    protected function maxBatchBytes(): int
    {
        return $this->maxBytes;
    }

    protected function maxBatchRecords(): int
    {
        return $this->maxRecords;
    }

    protected function perLineOverhead(): int
    {
        // The action line and its newline; "@timestamp" or a new timestamp field fits in the rest.
        return strlen(self::ACTION) + 1 + 40;
    }

    protected function fixedOverhead(): int
    {
        return 0;
    }

    protected function deliver(array $lines): void
    {
        $headers = $this->headers;
        $headers['Content-Type'] = 'application/x-ndjson';

        $body = $this->compress(self::body($lines), $headers);

        $response = $this->sender->send(new HttpRequest('POST', $this->url, $headers, $body, $this->options->timeout, $this->options->connectTimeout));

        $this->checkItems($response, $lines);
    }

    /**
     * Reports the lines whose documents failed, if any did.
     *
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    private function checkItems(HttpResponse $response, array $lines): void
    {
        // The common case, answered without decoding the item list.
        if (str_contains(substr($response->body, 0, 64), '"errors":false')) {
            return;
        }

        $decoded = json_decode($response->body, true);
        $items = is_array($decoded) ? ($decoded['items'] ?? null) : null;

        if (! is_array($decoded) || ($decoded['errors'] ?? null) === false) {
            return;
        }

        if (! is_array($items) || count($items) !== count($lines)) {
            // Cannot tell which documents were stored; send them all again.
            throw DestinationException::deliveryFailed($this->name, 'bulk response did not list one result per document: '.$response->excerpt(), retryable: true, status: $response->status);
        }

        $retryable = [];
        $refused = [];
        $reason = '';

        foreach (array_values($items) as $index => $item) {
            $result = is_array($item) ? reset($item) : null;
            $status = is_array($result) && is_int($result['status'] ?? null) ? $result['status'] : 0;

            if ($status >= 200 && $status < 300) {
                continue;
            }

            if ($reason === '' && is_array($result) && is_array($result['error'] ?? null)) {
                $error = $result['error'];
                $reason = sprintf('%s: %s', is_string($error['type'] ?? null) ? $error['type'] : 'error', is_string($error['reason'] ?? null) ? $error['reason'] : 'no reason given');
            }

            if ($status === 429 || $status >= 500 || $status === 0) {
                $retryable[] = $lines[$index];
            } else {
                $refused[] = $lines[$index];
            }
        }

        if ($retryable === [] && $refused === []) {
            return;
        }

        $cause = DestinationException::deliveryFailed(
            $this->name,
            sprintf('%d document(s) failed (%s)', count($retryable) + count($refused), $reason === '' ? 'no reason given' : $reason),
            retryable: $retryable !== [],
            rejected: $retryable === [],
        );

        $failed = [...$retryable, ...$refused];

        throw count($failed) === count($lines) ? $cause : DestinationException::partial($this->name, $failed, $cause);
    }

    /**
     * @return array<string, string>
     *
     * @throws ConfigurationException
     */
    private static function headers(ConfigReader $reader): array
    {
        $apiKey = $reader->nullableString('api_key');
        $username = $reader->nullableString('username');

        if ($apiKey !== null && $username !== null) {
            throw ConfigurationException::invalidValue($reader->path('api_key'), 'unset when username is set (use one of api_key or username and password)', '[hidden]');
        }

        $value = match (true) {
            $apiKey !== null => 'ApiKey '.$apiKey,
            $username !== null => 'Basic '.base64_encode($username.':'.($reader->nullableString('password') ?? '')),
            default => null,
        };

        if ($value === null) {
            return [];
        }

        if (preg_match('/[\r\n]/', $value) === 1) {
            throw ConfigurationException::invalidValue($reader->path('api_key'), 'a single line value', '[hidden]');
        }

        return ['Authorization' => $value];
    }
}
