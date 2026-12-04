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
 * Sends logs to Datadog through the HTTP logs intake (API v2).
 *
 * Datadog's reserved attributes (ddsource, service, hostname, ddtags) are
 * added to every record by splicing a prepared prefix into each line, so
 * records are not re-encoded. Limits respected: 5 MB uncompressed and
 * 1,000 logs per request. Payloads are gzipped, as Datadog recommends.
 *
 * Records carrying an OpenTelemetry trace id (extra.trace_id, from request
 * correlation) also get a "dd" object with trace_id and span_id in
 * Datadog's format, the unsigned decimal of the low 64 bits, so Datadog
 * links the log to its trace. Only those lines are decoded.
 */
final class DatadogDestination extends AbstractHttpDestination
{
    private const MAX_PAYLOAD_BYTES = 5_000_000;

    private const MAX_RECORDS = 1000;

    /** The longest "dd" object added for trace correlation: two 20 digit ids. */
    private const MAX_TRACE_FIELDS_BYTES = 74;

    /** Fields added to the front of every record, ending in a comma. */
    private readonly string $reservedFields;

    /**
     * @param  array<string, string>  $reserved  Datadog reserved attributes to add to every record.
     */
    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $apiKey,
        array $reserved,
    ) {
        parent::__construct($name, $sender, $options);

        $fields = '';

        foreach ($reserved as $field => $value) {
            $fields .= self::json($field).':'.self::json($value).',';
        }

        $this->reservedFields = '{'.$fields;
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(string $name, array $config, HttpDependencies $dependencies): self
    {
        $reader = new ConfigReader($config, "destinations.{$name}");
        $reader->onlyKeys([...DestinationRegistry::COMMON_KEYS, ...HttpOptions::KEYS, 'api_key', 'site', 'service', 'source', 'tags', 'hostname']);
        $options = HttpOptions::fromConfig($reader, compressByDefault: true);
        $site = strtolower($reader->string('site', 'datadoghq.com'));

        if (preg_match('/^[a-z0-9]+(\.[a-z0-9]+)+$/', $site) !== 1) {
            throw ConfigurationException::invalidValue($reader->path('site'), 'a Datadog site such as datadoghq.com or datadoghq.eu', $site);
        }

        $url = "https://http-intake.logs.{$site}/api/v2/logs";
        $dependencies->hosts->assertAllowed($url, $reader->path('site'));

        $candidates = [
            'ddsource' => $reader->string('source', 'laravel'),
            'service' => $reader->nullableString('service'),
            'hostname' => $reader->nullableString('hostname') ?? (gethostname() ?: null),
            'ddtags' => implode(',', $reader->stringList('tags')),
        ];

        $reserved = [];

        foreach ($candidates as $field => $value) {
            if ($value !== null && $value !== '') {
                $reserved[$field] = $value;
            }
        }

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            $url,
            $reader->string('api_key'),
            $reserved,
        );
    }

    /**
     * Keep secrets out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'url' => $this->url, 'apiKey' => '[hidden]'];
    }

    private static function json(string $value): string
    {
        // Strings always encode; INVALID_UTF8_SUBSTITUTE covers a host name with stray bytes.
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The "dd" trace fields for a line, ending in a comma, or an empty
     * string when the line has no valid trace id in its extra.
     */
    public static function traceFields(string $line): string
    {
        // Cheap check first, so lines without correlation are never decoded.
        if (! str_contains($line, '"trace_id":"')) {
            return '';
        }

        $record = json_decode($line, true);
        $extra = is_array($record) ? ($record['extra'] ?? null) : null;
        $traceId = is_array($extra) ? ($extra['trace_id'] ?? null) : null;

        if (! is_string($traceId) || preg_match('/^[0-9a-f]{32}$/', $traceId) !== 1) {
            return '';
        }

        $fields = '"trace_id":"'.self::unsignedDecimal(substr($traceId, 16)).'"';
        $spanId = $extra['span_id'] ?? null;

        if (is_string($spanId) && preg_match('/^[0-9a-f]{16}$/', $spanId) === 1) {
            $fields .= ',"span_id":"'.self::unsignedDecimal($spanId).'"';
        }

        return '"dd":{'.$fields.'},';
    }

    /**
     * 16 hex digits as an unsigned 64 bit decimal. PHP integers are signed,
     * so the value is built in an int and printed with %u, which reads the
     * same 64 bits as unsigned.
     */
    private static function unsignedDecimal(string $hex): string
    {
        $high = (int) hexdec(substr($hex, 0, 8));
        $low = (int) hexdec(substr($hex, 8, 8));

        return sprintf('%u', ($high << 32) | $low);
    }

    protected function maxBatchBytes(): int
    {
        return self::MAX_PAYLOAD_BYTES;
    }

    protected function maxBatchRecords(): int
    {
        return self::MAX_RECORDS;
    }

    protected function perLineOverhead(): int
    {
        // The comma between records, plus the injected fields minus the brace
        // they replace, plus room for trace correlation fields.
        return 1 + strlen($this->reservedFields) - 1 + self::MAX_TRACE_FIELDS_BYTES;
    }

    protected function deliver(array $lines): void
    {
        $headers = [
            'DD-API-KEY' => $this->apiKey,
            'Content-Type' => 'application/json',
        ];

        $items = [];

        foreach ($lines as $line) {
            // Each line is "{...}\n": replace the brace with the added fields and drop the newline.
            $items[] = $this->reservedFields.self::traceFields($line).substr($line, 1, -1);
        }

        $body = $this->compress('['.implode(',', $items).']', $headers);

        $this->sender->send(new HttpRequest('POST', $this->url, $headers, $body, $this->options->timeout, $this->options->connectTimeout));
    }
}
