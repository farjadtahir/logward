<?php

declare(strict_types=1);

use Logward\Config\GateSettings;
use Logward\Handlers\RecordGate;
use Monolog\Level;
use Monolog\LogRecord;

function gateRecord(string $message, Level $level = Level::Info): LogRecord
{
    return new LogRecord(new DateTimeImmutable, 'app', $level, $message);
}

/**
 * @param  list<LogRecord>  $records
 * @return list<string>
 */
function messages(array $records): array
{
    return array_map(fn (LogRecord $r): string => $r->message, $records);
}

it('passes everything through when nothing is configured', function (): void {
    $gate = new RecordGate(new GateSettings);

    expect(messages($gate->admit(gateRecord('a'))))->toBe(['a'])
        ->and($gate->drain())->toBe([]);
});

it('samples by level', function (): void {
    $rolls = [0.05, 0.5, 0.95];
    $gate = new RecordGate(new GateSettings(sampling: [Level::Debug->value => 0.1]), random: function () use (&$rolls): float {
        return array_shift($rolls) ?? 0.0;
    });

    expect($gate->admit(gateRecord('kept', Level::Debug)))->toHaveCount(1)
        ->and($gate->admit(gateRecord('dropped', Level::Debug)))->toBe([])
        ->and($gate->admit(gateRecord('dropped', Level::Debug)))->toBe([])
        ->and($gate->admit(gateRecord('errors are not sampled', Level::Error)))->toHaveCount(1);
});

it('folds runs of identical records into one summary', function (): void {
    $gate = new RecordGate(new GateSettings(dedupe: true));

    $out = [];
    foreach (['boom', 'boom', 'boom', 'other'] as $message) {
        $out = [...$out, ...$gate->admit(gateRecord($message))];
    }

    expect(messages($out))->toBe(['boom', 'Previous message repeated 2 more time(s): boom', 'other']);
});

it('emits a pending repeat summary when drained', function (): void {
    $gate = new RecordGate(new GateSettings(dedupe: true));
    $gate->admit(gateRecord('x'));
    $gate->admit(gateRecord('x'));

    expect(messages($gate->drain()))->toBe(['Previous message repeated 1 more time(s): x'])
        ->and(messages($gate->admit(gateRecord('x'))))->toBe(['x']);
});

it('limits records per second and reports what it dropped', function (): void {
    $now = 1000.2;
    $gate = new RecordGate(new GateSettings(rateLimit: 2), clock: function () use (&$now): float {
        return $now;
    });

    $kept = [];
    foreach (range(1, 5) as $n) {
        $kept = [...$kept, ...$gate->admit(gateRecord("r{$n}"))];
    }

    expect(messages($kept))->toBe(['r1', 'r2']);

    $now = 1001.1;
    $next = $gate->admit(gateRecord('r6'));

    expect(messages($next))->toBe(['Logward dropped 3 record(s) over the rate limit of 2 per second.', 'r6'])
        ->and($next[0]->level)->toBe(Level::Warning);
});

it('reports dropped records when drained before the second ends', function (): void {
    $gate = new RecordGate(new GateSettings(rateLimit: 1), clock: fn (): float => 50.0);
    $gate->admit(gateRecord('a'));
    $gate->admit(gateRecord('b'));

    expect(messages($gate->drain()))->toBe(['Logward dropped 1 record(s) over the rate limit of 1 per second.']);
});

it('shares the rate limit across workers through the state store', function (): void {
    $store = new Logward\State\MemoryStore;
    $settings = new GateSettings(rateLimit: 5, sharedRateLimit: true);
    $clock = fn (): float => 2000.5;
    $first = new RecordGate($settings, $store, $clock);
    $second = new RecordGate($settings, $store, $clock);

    $admitted = 0;

    foreach (range(1, 4) as $n) {
        $admitted += count($first->admit(gateRecord("a{$n}")));
        $admitted += count($second->admit(gateRecord("b{$n}")));
    }

    expect($admitted)->toBe(5);
});

it('falls back to counting locally when the shared store is unavailable', function (): void {
    $broken = new class implements Logward\Contracts\StateStore
    {
        public function get(string $key): ?string
        {
            return null;
        }

        public function put(string $key, string $value, int $ttlSeconds): void {}

        public function forget(string $key): void {}

        public function increment(string $key, int $by, int $ttlSeconds): ?int
        {
            return null;
        }
    };

    $gate = new RecordGate(new GateSettings(rateLimit: 2, sharedRateLimit: true), $broken, fn (): float => 10.0);

    $admitted = 0;

    foreach (range(1, 5) as $n) {
        $admitted += count($gate->admit(gateRecord("r{$n}")));
    }

    expect($admitted)->toBe(2);
});
