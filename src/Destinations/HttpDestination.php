<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Exceptions\ConfigurationException;
use Logward\Support\ConfigReader;
use Logward\Transport\HttpDependencies;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpSender;
use SensitiveParameter;

/**
 * Posts batches to any HTTP endpoint you run: a collector, a SIEM, a
 * webhook.
 *
 * Formats: "ndjson" (one JSON record per line, the default) or "json" (a
 * JSON array). With a signing secret, every request carries
 *
 *     X-Logward-Timestamp: 1765000000
 *     X-Logward-Signature: sha256=<hex HMAC of "{timestamp}.{body}">
 *
 * where body is exactly the bytes sent (after compression, if on). The
 * receiver recomputes the HMAC, compares it in constant time, and rejects
 * old timestamps to stop replays.
 */
final class HttpDestination extends AbstractHttpDestination
{
    /**
     * @param  array<string, string>  $headers  Extra headers sent with every request.
     */
    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        private readonly string $format,
        private readonly array $headers,
        #[SensitiveParameter] private readonly ?string $signingSecret,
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
        $reader->onlyKeys([...DestinationRegistry::COMMON_KEYS, ...HttpOptions::KEYS, 'url', 'allow_http', 'format', 'headers', 'signing_secret', 'max_batch_bytes', 'max_batch_records']);
        $options = HttpOptions::fromConfig($reader, compressByDefault: false);

        $url = $reader->string('url');
        $dependencies->hosts->assertAllowed($url, $reader->path('url'), $reader->bool('allow_http', false));

        $format = $reader->string('format', 'ndjson');

        if (! in_array($format, ['ndjson', 'json'], true)) {
            throw ConfigurationException::invalidValue($reader->path('format'), 'ndjson or json', $format);
        }

        $headers = $reader->stringMap('headers');

        foreach ($headers as $header => $value) {
            // Stops header injection through a value that contains a line break.
            if (preg_match('/^[A-Za-z0-9\-]+$/', $header) !== 1 || preg_match('/[\r\n]/', $value) === 1) {
                throw ConfigurationException::invalidValue($reader->path("headers.{$header}"), 'a valid header name and a single line value', $header);
            }
        }

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            $url,
            $format,
            $headers,
            $reader->nullableString('signing_secret'),
            $reader->int('max_batch_bytes', 1_000_000, 1024),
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
        return ['name' => $this->name, 'url' => $this->url, 'format' => $this->format, 'signingSecret' => $this->signingSecret === null ? null : '[hidden]'];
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
        return 1;
    }

    protected function fixedOverhead(): int
    {
        return $this->format === 'json' ? 2 : 0;
    }

    protected function deliver(array $lines): void
    {
        $headers = $this->headers;
        $headers['Content-Type'] = $this->format === 'json' ? 'application/json' : 'application/x-ndjson';

        $body = $this->compress($this->format === 'json' ? $this->jsonArray($lines) : implode('', $lines), $headers);

        if ($this->signingSecret !== null) {
            $timestamp = (string) time();
            $headers['X-Logward-Timestamp'] = $timestamp;
            $headers['X-Logward-Signature'] = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $this->signingSecret);
        }

        $this->sender->send(new HttpRequest('POST', $this->url, $headers, $body, $this->options->timeout, $this->options->connectTimeout));
    }
}
