<?php

declare(strict_types=1);

namespace Logward\Formatters;

use Monolog\Formatter\NormalizerFormatter;
use Monolog\LogRecord;

/**
 * Formats each record as one line of JSON (the JSON Lines format).
 *
 * JSON Lines is what Azure Monitor, Datadog and most log shippers ingest,
 * and it doubles as log injection protection: a newline inside a message is
 * escaped as \n, so user input can never forge an extra log line.
 *
 * Output shape, with empty context and extra omitted to save bytes:
 *
 *     {"timestamp":"2026-12-04T10:15:30.123+00:00","level":"error","channel":"production","message":"...","context":{...},"extra":{...}}
 */
final class JsonLinesFormatter extends NormalizerFormatter
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    /**
     * @param  int  $maxDepth  Nesting levels kept before Monolog cuts a value off.
     * @param  int  $maxItems  Items kept per array, which bounds the size of one line.
     */
    public function __construct(int $maxDepth = 9, int $maxItems = 1000)
    {
        // ISO 8601 with milliseconds; the channel's logger is set to UTC.
        parent::__construct('Y-m-d\TH:i:s.vP');

        $this->setMaxNormalizeDepth($maxDepth);
        $this->setMaxNormalizeItemCount($maxItems);
    }

    public function format(LogRecord $record): string
    {
        /** @var array{datetime: string, message: string, context: array<mixed>, extra: array<mixed>} $normalized */
        $normalized = parent::format($record);

        $payload = [
            'timestamp' => $normalized['datetime'],
            'level' => $record->level->toPsrLogLevel(),
            'channel' => $record->channel,
            'message' => $normalized['message'],
        ];

        if ($normalized['context'] !== []) {
            $payload['context'] = $normalized['context'];
        }

        if ($normalized['extra'] !== []) {
            $payload['extra'] = $normalized['extra'];
        }

        return $this->encode($payload, $record)."\n";
    }

    /**
     * @param  array<LogRecord>  $records
     */
    public function formatBatch(array $records): string
    {
        $output = '';

        foreach ($records as $record) {
            $output .= $this->format($record);
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload, LogRecord $record): string
    {
        $json = json_encode($payload, self::JSON_FLAGS);

        if ($json !== false) {
            return $json;
        }

        // Only reachable on errors PARTIAL_OUTPUT cannot recover from, such as
        // a depth overflow. Keep the event, lose the detail, say why.
        $fallback = json_encode([
            'timestamp' => $payload['timestamp'],
            'level' => $record->level->toPsrLogLevel(),
            'channel' => $record->channel,
            'message' => '[logward: record could not be encoded]',
            'error' => json_last_error_msg(),
        ], self::JSON_FLAGS);

        return $fallback === false ? '{"message":"[logward: record could not be encoded]"}' : $fallback;
    }
}
