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
 * Sends logs to Grafana Loki through its JSON push API,
 *
 *     POST {url}/loki/api/v1/push
 *
 * Each Logward line becomes one log entry, unchanged, so LogQL's "| json"
 * parses every field. Entries are grouped into streams by their labels:
 * the fixed labels from config plus, by default, level and channel. Those
 * are read from the start of each line, where the formatter always writes
 * timestamp, level and channel, so lines are not decoded. Labels should
 * stay few and low in variety; request and trace ids belong in structured
 * metadata (Loki 3), which is filled from the listed extra fields.
 *
 * Works with self hosted Loki (optionally multi tenant, through
 * X-Scope-OrgID) and Grafana Cloud (basic auth with the stack's user id and
 * an access token).
 */
final class LokiDestination extends AbstractHttpDestination
{
    private const PUSH_PATH = '/loki/api/v1/push';

    /** Labels that can be taken from each record. */
    private const DYNAMIC_LABELS = ['level', 'channel'];

    /** Bytes added around each line: timestamp, quotes, brackets and commas. */
    private const PER_LINE_OVERHEAD = 32;

    /** The start every formatted record has: timestamp with offset, level and channel. */
    private const RECORD_START = '/^\{"timestamp":"(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)\.(\d{3})([+-])(\d\d):(\d\d)","level":"([a-z]+)","channel":"((?:[^"\\\\]|\\\\.)*)"/';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * @param  array<string, string>  $labels  Fixed labels on every stream.
     * @param  list<string>  $dynamicLabels  Record fields used as labels: level, channel.
     * @param  list<string>  $metadataFields  Extra fields sent as structured metadata.
     * @param  array<string, string>  $headers  Authentication and tenant headers.
     */
    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        private readonly array $labels,
        private readonly array $dynamicLabels,
        private readonly array $metadataFields,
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
            'url', 'allow_http', 'labels', 'dynamic_labels', 'structured_metadata', 'tenant', 'username', 'password', 'token',
            'max_batch_bytes', 'max_batch_records',
        ]);
        $options = HttpOptions::fromConfig($reader, compressByDefault: true);

        $url = rtrim($reader->string('url'), '/');
        $url = str_ends_with($url, self::PUSH_PATH) ? $url : $url.self::PUSH_PATH;
        $dependencies->hosts->assertAllowed($url, $reader->path('url'), $reader->bool('allow_http', false));

        $labels = $reader->stringMap('labels');

        foreach ($labels as $label => $value) {
            self::assertLabelName($label, $reader->path("labels.{$label}"));

            if ($value === '') {
                throw ConfigurationException::invalidValue($reader->path("labels.{$label}"), 'a non empty string', $value);
            }
        }

        // Unset or null keeps the default; an empty list turns dynamic labels off.
        $dynamic = ($config['dynamic_labels'] ?? null) === null ? self::DYNAMIC_LABELS : $reader->stringList('dynamic_labels');

        foreach ($dynamic as $label) {
            if (! in_array($label, self::DYNAMIC_LABELS, true)) {
                throw ConfigurationException::invalidValue($reader->path('dynamic_labels'), 'a list of level and channel', $label);
            }

            if (array_key_exists($label, $labels)) {
                throw ConfigurationException::invalidValue($reader->path("labels.{$label}"), 'a label not also listed in dynamic_labels', $label);
            }
        }

        if ($labels === [] && $dynamic === []) {
            throw ConfigurationException::invalidValue($reader->path('labels'), 'at least one label, because Loki needs one per stream', []);
        }

        $metadata = $reader->stringList('structured_metadata');

        foreach ($metadata as $field) {
            self::assertLabelName($field, $reader->path('structured_metadata'));
        }

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            $url,
            $labels,
            array_values(array_unique($dynamic)),
            array_values(array_unique($metadata)),
            self::headers($reader),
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
        return ['name' => $this->name, 'url' => $this->url, 'labels' => $this->labels, 'headers' => '[hidden]'];
    }

    /**
     * The push body for a batch: one stream per distinct label set, each
     * entry the original line with its timestamp in nanoseconds.
     *
     * @param  list<string>  $lines
     */
    public function body(array $lines): string
    {
        $streams = [];
        $now = null;

        foreach ($lines as $line) {
            $line = rtrim($line, "\n");
            $labels = $this->labels;

            if (preg_match(self::RECORD_START, $line, $match) === 1) {
                $timestamp = self::nanoseconds($match);
                $fields = ['level' => $match[11], 'channel' => self::unescape($match[12])];
            } else {
                // An encrypted line, or one from a custom formatter: no readable fields.
                $now ??= self::nowInNanoseconds();
                $timestamp = $now;
                $fields = ['level' => 'unknown', 'channel' => 'unknown'];
            }

            foreach ($this->dynamicLabels as $label) {
                $labels[$label] = $fields[$label] === '' ? 'unknown' : $fields[$label];
            }

            // Fixed labels come first and dynamic ones in config order, so equal sets give equal keys.
            $key = (string) json_encode($labels, self::JSON_FLAGS);
            $entry = '["'.$timestamp.'",'.json_encode($line, self::JSON_FLAGS).$this->metadata($line).']';

            if (isset($streams[$key])) {
                $streams[$key] .= ','.$entry;
            } else {
                $streams[$key] = $entry;
            }
        }

        $parts = [];

        foreach ($streams as $key => $entries) {
            $parts[] = '{"stream":'.$key.',"values":['.$entries.']}';
        }

        return '{"streams":['.implode(',', $parts).']}';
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
        return self::PER_LINE_OVERHEAD;
    }

    protected function fixedOverhead(): int
    {
        // The wrapper, plus room for a handful of stream headers.
        return 1024;
    }

    protected function deliver(array $lines): void
    {
        $headers = $this->headers;
        $headers['Content-Type'] = 'application/json';

        $body = $this->compress($this->body($lines), $headers);

        $this->sender->send(new HttpRequest('POST', $this->url, $headers, $body, $this->options->timeout, $this->options->connectTimeout));
    }

    /**
     * Structured metadata for a line: the listed extra fields that are
     * present as scalars, as a JSON object of strings with a leading comma,
     * or an empty string. Only lines with an extra section are decoded.
     */
    private function metadata(string $line): string
    {
        if ($this->metadataFields === [] || ! str_contains($line, '"extra":{')) {
            return '';
        }

        $record = json_decode($line, true);
        $extra = is_array($record) ? ($record['extra'] ?? null) : null;

        if (! is_array($extra)) {
            return '';
        }

        $metadata = [];

        foreach ($this->metadataFields as $field) {
            $value = $extra[$field] ?? null;

            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                $metadata[$field] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $metadata === [] ? '' : ','.json_encode($metadata, self::JSON_FLAGS);
    }

    /**
     * Unix time in nanoseconds, as the string Loki requires, from the
     * timestamp parts matched at the start of a record.
     *
     * @param  array<int, string>  $match
     */
    private static function nanoseconds(array $match): string
    {
        $seconds = (int) gmmktime((int) $match[4], (int) $match[5], (int) $match[6], (int) $match[2], (int) $match[3], (int) $match[1]);
        $offset = ((int) $match[9] * 3600 + (int) $match[10] * 60) * ($match[8] === '-' ? -1 : 1);

        return ($seconds - $offset).$match[7].'000000';
    }

    private static function nowInNanoseconds(): string
    {
        $now = microtime(true);
        $seconds = (int) $now;

        return $seconds.sprintf('%06d', (int) (($now - $seconds) * 1_000_000)).'000';
    }

    private static function unescape(string $json): string
    {
        if (! str_contains($json, '\\')) {
            return $json;
        }

        $decoded = json_decode('"'.$json.'"');

        return is_string($decoded) ? $decoded : $json;
    }

    /**
     * Loki label names follow Prometheus: letters, digits and underscores,
     * not starting with a digit.
     *
     * @throws ConfigurationException
     */
    private static function assertLabelName(string $name, string $path): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw ConfigurationException::invalidValue($path, 'names of letters, digits and underscores, not starting with a digit', $name);
        }
    }

    /**
     * @return array<string, string>
     *
     * @throws ConfigurationException
     */
    private static function headers(ConfigReader $reader): array
    {
        $headers = [];
        $token = $reader->nullableString('token');
        $username = $reader->nullableString('username');
        $password = $reader->nullableString('password');
        $tenant = $reader->nullableString('tenant');

        if ($token !== null && $username !== null) {
            throw ConfigurationException::invalidValue($reader->path('token'), 'unset when username is set (use one of token or username and password)', '[hidden]');
        }

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        } elseif ($username !== null) {
            $headers['Authorization'] = 'Basic '.base64_encode($username.':'.($password ?? ''));
        }

        if ($tenant !== null) {
            if (preg_match('/^[A-Za-z0-9!\-_.*\'()|]{1,150}$/', $tenant) !== 1) {
                throw ConfigurationException::invalidValue($reader->path('tenant'), 'a Loki tenant id', $tenant);
            }

            $headers['X-Scope-OrgID'] = $tenant;
        }

        foreach ($headers as $value) {
            if (preg_match('/[\r\n]/', $value) === 1) {
                throw ConfigurationException::invalidValue($reader->path('token'), 'a single line value', '[hidden]');
            }
        }

        return $headers;
    }
}
