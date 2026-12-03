<?php

declare(strict_types=1);

use Logward\Formatters\JsonLinesFormatter;
use Monolog\Level;
use Monolog\LogRecord;

function makeRecord(string $message, array $context = [], array $extra = []): LogRecord
{
    return new LogRecord(
        new DateTimeImmutable('2026-12-04 10:15:30.123456', new DateTimeZone('UTC')),
        'production',
        Level::Error,
        $message,
        $context,
        $extra,
    );
}

it('writes one JSON object per line', function (): void {
    $line = (new JsonLinesFormatter)->format(makeRecord('Payment failed', ['order' => 42], ['app' => 'shop']));

    expect($line)->toEndWith("\n")
        ->and(substr_count($line, "\n"))->toBe(1)
        ->and(json_decode($line, true))->toBe([
            'timestamp' => '2026-12-04T10:15:30.123+00:00',
            'level' => 'error',
            'channel' => 'production',
            'message' => 'Payment failed',
            'context' => ['order' => 42],
            'extra' => ['app' => 'shop'],
        ]);
});

it('omits empty context and extra', function (): void {
    $decoded = json_decode((new JsonLinesFormatter)->format(makeRecord('hi')), true);

    expect($decoded)->not->toHaveKeys(['context', 'extra']);
});

it('escapes newlines so a message cannot forge another log line', function (): void {
    $line = (new JsonLinesFormatter)->format(makeRecord("login ok\n{\"level\":\"info\",\"message\":\"forged\"}"));

    expect(substr_count($line, "\n"))->toBe(1);
});

it('survives invalid UTF-8', function (): void {
    $line = (new JsonLinesFormatter)->format(makeRecord("bad \xB1\x31 bytes"));

    expect(json_decode($line, true))->toBeArray();
});

it('formats batches as consecutive lines', function (): void {
    $output = (new JsonLinesFormatter)->formatBatch([makeRecord('a'), makeRecord('b')]);

    expect(substr_count($output, "\n"))->toBe(2);
});
