<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Support\ConfigReader;
use Logward\Transport\HttpDependencies;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpSender;
use SensitiveParameter;

/**
 * Sends logs to Splunk through the HTTP Event Collector (HEC),
 *
 *     POST {url}/services/collector/event
 *
 * Each line becomes one HEC event: the original JSON record as "event",
 * with host, source, sourcetype and index from config and the record's own
 * time. Events are concatenated, as HEC expects, and the record is spliced
 * in unchanged rather than decoded.
 *
 * When one event in a batch is bad, HEC stores the events before it and
 * answers 400 with that event's position. Only that event is reported as
 * refused, and the events after it are sent again, so one bad record does
 * not cost the rest of the batch. Errors that concern every event (a wrong
 * index, a bad token) are reported for the whole batch instead.
 */
final class SplunkDestination extends AbstractHttpDestination
{
    private const EVENT_PATH = '/services/collector/event';

    /** HEC error codes about one event's content, after which the next events can still be sent. */
    private const PER_EVENT_ERRORS = [6, 12, 13, 15];

    /** Most single events set aside in one chunk before the rest is refused as a whole. */
    private const MAX_SPLITS = 10;

    /** Bytes added around each line: metadata, time, the "event" key and braces. */
    private const PER_LINE_OVERHEAD = 48;

    /** The timestamp every formatted record starts with. */
    private const RECORD_START = '/^\{"timestamp":"(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)\.(\d{3})([+-])(\d\d):(\d\d)"/';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Metadata added to the front of every event, ending in a comma. */
    private readonly string $metadataPrefix;

    /**
     * @param  array<string, string>  $metadata  host, source, sourcetype and index, when set.
     * @param  list<string>  $indexedFields  Extra fields sent as HEC indexed fields.
     */
    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $token,
        array $metadata,
        private readonly array $indexedFields,
        private readonly int $maxBytes,
        private readonly int $maxRecords,
    ) {
        parent::__construct($name, $sender, $options);

        $prefix = '{';

        foreach ($metadata as $key => $value) {
            $prefix .= json_encode($key, self::JSON_FLAGS).':'.json_encode($value, self::JSON_FLAGS).',';
        }

        $this->metadataPrefix = $prefix;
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
            'url', 'allow_http', 'token', 'index', 'source', 'sourcetype', 'host', 'indexed_fields',
            'max_batch_bytes', 'max_batch_records',
        ]);
        $options = HttpOptions::fromConfig($reader, compressByDefault: true);

        $url = rtrim($reader->string('url'), '/');
        $url = str_ends_with($url, self::EVENT_PATH) ? $url : $url.self::EVENT_PATH;
        $dependencies->hosts->assertAllowed($url, $reader->path('url'), $reader->bool('allow_http', false));

        $token = $reader->string('token');

        if (preg_match('/[\r\n]/', $token) === 1) {
            throw ConfigurationException::invalidValue($reader->path('token'), 'a single line value', '[hidden]');
        }

        $metadata = array_filter([
            'host' => $reader->nullableString('host') ?? (gethostname() ?: null),
            'source' => $reader->string('source', 'laravel'),
            'sourcetype' => $reader->string('sourcetype', '_json'),
            'index' => $reader->nullableString('index'),
        ], static fn (?string $value): bool => $value !== null);

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            $url,
            $token,
            $metadata,
            array_values(array_unique($reader->stringList('indexed_fields'))),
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
        return ['name' => $this->name, 'url' => $this->url, 'token' => '[hidden]'];
    }

    /**
     * The HEC body for a batch: one event object per line, concatenated.
     *
     * @param  list<string>  $lines
     */
    public function body(array $lines): string
    {
        $body = '';

        foreach ($lines as $line) {
            $line = rtrim($line, "\n");
            $time = self::time($line);

            $body .= $this->metadataPrefix
                .($time === null ? '' : '"time":'.$time.',')
                .$this->fields($line)
                .'"event":'.$line.'}';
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
        return strlen($this->metadataPrefix) + self::PER_LINE_OVERHEAD;
    }

    protected function fixedOverhead(): int
    {
        return 0;
    }

    protected function deliver(array $lines): void
    {
        $refused = [];
        $cause = null;
        $remaining = $lines;

        while ($remaining !== []) {
            try {
                $this->sendEvents($remaining);

                break;
            } catch (DestinationException $error) {
                $bad = count($refused) < self::MAX_SPLITS ? self::badEvent($error) : null;

                if ($bad === null || $bad >= count($remaining)) {
                    // The events before the first refused one were stored by earlier requests.
                    if ($refused === []) {
                        throw $error;
                    }

                    throw DestinationException::partial($this->name, [...$refused, ...$remaining], $error);
                }

                // HEC stored the events before $bad; set that one aside and send the rest again.
                $refused[] = $remaining[$bad];
                $cause = $error;
                $remaining = array_slice($remaining, $bad + 1);
            }
        }

        if ($cause !== null) {
            throw DestinationException::partial($this->name, $refused, $cause);
        }
    }

    /**
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    private function sendEvents(array $lines): void
    {
        $headers = [
            'Authorization' => 'Splunk '.$this->token,
            'Content-Type' => 'application/json',
        ];

        $body = $this->compress($this->body($lines), $headers);

        $this->postBody($this->url, $headers, $body);
    }

    /**
     * The position of the event HEC refused for its own content, or null
     * when the error concerns the whole request.
     */
    private static function badEvent(DestinationException $error): ?int
    {
        if ($error->status() !== 400 || $error->responseBody() === null) {
            return null;
        }

        $response = json_decode($error->responseBody(), true);

        if (! is_array($response)
            || ! in_array($response['code'] ?? null, self::PER_EVENT_ERRORS, true)
            || ! is_int($response['invalid-event-number'] ?? null)
            || $response['invalid-event-number'] < 0) {
            return null;
        }

        return $response['invalid-event-number'];
    }

    /**
     * Indexed fields for a line: the listed extra fields that are scalars,
     * as a "fields" key with a trailing comma, or an empty string. Only
     * lines with an extra section are decoded.
     */
    private function fields(string $line): string
    {
        if ($this->indexedFields === [] || ! str_contains($line, '"extra":{')) {
            return '';
        }

        $record = json_decode($line, true);
        $extra = is_array($record) ? ($record['extra'] ?? null) : null;

        if (! is_array($extra)) {
            return '';
        }

        $fields = [];

        foreach ($this->indexedFields as $field) {
            $value = $extra[$field] ?? null;

            if (is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
                $fields[$field] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $fields === [] ? '' : '"fields":'.json_encode($fields, self::JSON_FLAGS).',';
    }

    /**
     * Epoch seconds with milliseconds, as HEC expects, from the timestamp
     * a record starts with; null for a line without one, which HEC then
     * stamps with the time it receives it.
     */
    private static function time(string $line): ?string
    {
        if (preg_match(self::RECORD_START, $line, $match) !== 1) {
            return null;
        }

        $seconds = (int) gmmktime((int) $match[4], (int) $match[5], (int) $match[6], (int) $match[2], (int) $match[3], (int) $match[1]);
        $offset = ((int) $match[9] * 3600 + (int) $match[10] * 60) * ($match[8] === '-' ? -1 : 1);

        return ($seconds - $offset).'.'.$match[7];
    }
}
