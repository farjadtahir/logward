<?php

declare(strict_types=1);

use Logward\Config\BufferSettings;
use Logward\Config\DetailProfile;
use Logward\Handlers\DestinationBuffer;
use Logward\Handlers\LogwardHandler;
use Logward\Processors\DetailProfileProcessor;
use Logward\Processors\ProcessorPipeline;
use Logward\Processors\RedactionProcessor;
use Logward\Redaction\Redactor;
use Logward\Support\FallbackWriter;
use Logward\Tests\Fakes\FakeDestination;
use Monolog\Level;
use Monolog\Logger;

/**
 * @return array{Logger, FakeDestination, FakeDestination, ArrayObject<int, string>}
 */
function handlerFixture(array $processors = [], Level $level = Level::Info): array
{
    $notices = new ArrayObject;
    $fallback = new FallbackWriter(null, function (string $message) use ($notices): void {
        $notices[] = $message;
    });

    $first = new FakeDestination('first');
    $second = new FakeDestination('second');
    $settings = new BufferSettings(100, 1_000_000, 0);

    $handler = new LogwardHandler([
        new DestinationBuffer($first, $settings, $fallback),
        new DestinationBuffer($second, $settings, $fallback),
    ], $fallback, $level);

    if ($processors !== []) {
        $handler->pushProcessor(new ProcessorPipeline($processors));
    }

    return [new Logger('test', [$handler]), $first, $second, $notices];
}

it('formats once and fans the line out to every destination', function (): void {
    [$logger, $first, $second] = handlerFixture();

    $logger->info('hello');
    $logger->close();

    expect($first->lines())->toHaveCount(1)
        ->and($first->lines())->toBe($second->lines());
});

it('skips records below the channel level before any processing', function (): void {
    $calls = 0;
    $counter = function ($record) use (&$calls) {
        $calls++;

        return $record;
    };

    [$logger, $first] = handlerFixture([$counter], Level::Warning);

    $logger->debug('ignored');
    $logger->info('ignored');
    $logger->close();

    expect($calls)->toBe(0)
        ->and($first->lines())->toBe([]);
});

it('runs processors in the given order with redaction last', function (): void {
    $profile = new DetailProfile('standard', true, true, false, 10, 0);
    $addsEmail = function ($record) {
        $record->extra['contact'] = 'mail a@b.co';

        return $record;
    };

    [$logger, $first] = handlerFixture([
        $addsEmail,
        new DetailProfileProcessor($profile),
        new RedactionProcessor(new Redactor(redactionSettings())),
    ]);

    $logger->info('user a@b.co signed in', ['password' => 'secret']);
    $logger->close();

    $decoded = json_decode($first->lines()[0], true);

    expect($decoded['message'])->toBe('user [REDACTED] signed in')
        ->and($decoded['context']['password'])->toBe('[REDACTED]')
        ->and($decoded['extra']['contact'])->toBe('mail [REDACTED]');
});

it('never throws when a processor fails', function (): void {
    $explodes = fn () => throw new LogicException('processor bug');

    [$logger, $first, , $notices] = handlerFixture([$explodes]);

    $logger->info('still alive');
    $logger->close();

    expect($first->lines())->toBe([])
        ->and($notices)->toHaveCount(1)
        ->and($notices[0])->toContain('processor bug');
});

it('flushes buffered lines on reset', function (): void {
    [$logger, $first] = handlerFixture();

    $logger->info('queued');
    expect($first->lines())->toBe([]);

    $logger->reset();
    expect($first->lines())->toHaveCount(1);
});

it('runs the gate before processing and drains its summaries on flush', function (): void {
    $calls = 0;
    $counter = function ($record) use (&$calls) {
        $calls++;

        return $record;
    };

    $fallback = new FallbackWriter(null, fn () => null);
    $destination = new FakeDestination;
    $handler = new LogwardHandler(
        [new DestinationBuffer($destination, new BufferSettings(100, 1_000_000, 0), $fallback)],
        $fallback,
        Level::Info,
        gate: new Logward\Handlers\RecordGate(new Logward\Config\GateSettings(dedupe: true)),
    );
    $handler->pushProcessor(new ProcessorPipeline([$counter]));
    $logger = new Logger('test', [$handler]);

    $logger->debug('below level');
    $logger->info('same');
    $logger->info('same');
    $logger->info('same');
    $logger->close();

    $messages = array_map(fn (string $line): string => json_decode($line, true)['message'], $destination->lines());

    expect($messages)->toBe(['same', 'Previous message repeated 2 more time(s): same'])
        ->and($calls)->toBe(2);
});
