<?php

declare(strict_types=1);

use Logward\Config\DetailProfile;
use Logward\Correlation\CorrelationSettings;
use Logward\Correlation\TraceContext;
use Logward\Processors\DetailProfileProcessor;
use Logward\Processors\RedactionProcessor;
use Logward\Redaction\Redactor;
use Monolog\Level;
use Monolog\LogRecord;

function correlationRecord(array $extra): LogRecord
{
    return new LogRecord(new DateTimeImmutable, 'test', Level::Info, 'hello', [], $extra);
}

it('reads trace and parent span ids from a traceparent header', function (): void {
    expect(TraceContext::fromTraceparent('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'))
        ->toBe(['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'parent_span_id' => '00f067aa0ba902b7'])
        ->and(TraceContext::fromTraceparent(' 00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-01 '))
        ->toBe(['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'parent_span_id' => '00f067aa0ba902b7']);
});

it('rejects malformed and invalid traceparent headers', function (?string $header): void {
    expect(TraceContext::fromTraceparent($header))->toBeNull();
})->with([
    'missing' => [null],
    'empty' => [''],
    'reserved version' => ['ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
    'zero trace id' => ['00-00000000000000000000000000000000-00f067aa0ba902b7-01'],
    'zero span id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'],
    'short trace id' => ['00-4bf92f3577b34da6a3ce929d0e0e47-00f067aa0ba902b7-01'],
    'not hex' => ['00-4bf92f3577b34da6a3ce929d0e0e47zz-00f067aa0ba902b7-01'],
    'too long' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-'.str_repeat('x', 600)],
]);

it('falls back to the header when OpenTelemetry is not installed', function (): void {
    expect(TraceContext::fromOpenTelemetry())->toBeNull()
        ->and(TraceContext::resolve('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'))
        ->toBe(['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'parent_span_id' => '00f067aa0ba902b7']);
});

it('names the user field after the user mode', function (): void {
    expect((new CorrelationSettings(true, user: 'hash'))->userField())->toBe('user_hash')
        ->and((new CorrelationSettings(true, user: 'id'))->userField())->toBe('user_id')
        ->and((new CorrelationSettings(true))->userField())->toBeNull();
});

it('keeps correlation fields when the profile drops extra', function (): void {
    $processor = new DetailProfileProcessor(new DetailProfile('minimal', false, false, false, 0, 0), CorrelationSettings::FIELDS);

    $record = $processor(correlationRecord(['app' => 'shop', 'request_id' => 'abc', 'route' => 'orders.show']));

    expect($record->extra)->toBe(['request_id' => 'abc', 'route' => 'orders.show']);
});

it('leaves hex ids alone but still redacts anything else under those keys', function (): void {
    // A 32 character hex id containing a Luhn valid 16 digit run (a test card number).
    $traceId = 'a4111111111111111bcccccccccccccc';
    $plain = new RedactionProcessor(new Redactor(redactionSettings()));
    $aware = new RedactionProcessor(new Redactor(redactionSettings()), CorrelationSettings::HEX_FIELDS);

    expect($plain(correlationRecord(['trace_id' => $traceId]))->extra['trace_id'])->not->toBe($traceId)
        ->and($aware(correlationRecord(['trace_id' => $traceId, 'note' => 'jane@example.com']))->extra)
        ->toBe(['note' => '[REDACTED]', 'trace_id' => $traceId])
        ->and($aware(correlationRecord(['trace_id' => 'jane@example.com']))->extra)
        ->toBe(['trace_id' => '[REDACTED]']);
});
