<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Logward\Channel\LogwardChannelFactory;
use Logward\Contracts\Destination;
use Logward\Destinations\DestinationRegistry;
use Logward\Tests\Fakes\FakeDestination;

/**
 * Point Logward at a temp file and register a "secure" channel that uses it.
 */
function useLogward(string $path, array $overrides = []): void
{
    config()->set('logward', logwardConfig($path, $overrides));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production', 'level' => 'info']);
}

/**
 * @return list<array<string, mixed>>
 */
function readJsonLines(string $path): array
{
    $lines = array_filter(explode("\n", (string) file_get_contents($path)));

    return array_values(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
}

it('registers the logward driver and merges the default config', function (): void {
    expect(config('logward.channels.production.destinations'))->toBe(['local'])
        ->and(app(LogwardChannelFactory::class))->toBeInstanceOf(LogwardChannelFactory::class);
});

it('writes redacted JSON lines through a Laravel channel', function (): void {
    $path = logwardTempDir().'/secure.log';
    useLogward($path);

    Log::channel('secure')->debug('below the channel level');
    Log::channel('secure')->info('User jane@example.com logged in', ['password' => 'hunter2', 'user_id' => 9]);
    app(LogwardChannelFactory::class)->flushAll();

    $records = readJsonLines($path);

    expect($records)->toHaveCount(1)
        ->and($records[0]['level'])->toBe('info')
        ->and($records[0]['message'])->toBe('User [REDACTED] logged in')
        ->and($records[0]['context'])->toBe(['password' => '[REDACTED]', 'user_id' => 9])
        ->and($records[0]['extra'])->toBe(['app' => 'testing']);
});

it('leaves data untouched when PII is disabled for the channel', function (): void {
    $path = logwardTempDir().'/secure.log';
    useLogward($path, ['channels' => ['production' => ['pii' => false]]]);

    Log::channel('secure')->info('User jane@example.com logged in');
    app(LogwardChannelFactory::class)->flushAll();

    expect(readJsonLines($path)[0]['message'])->toBe('User jane@example.com logged in');
});

it('flushes buffers when the application terminates', function (): void {
    $path = logwardTempDir().'/secure.log';
    useLogward($path);

    Log::channel('secure')->info('buffered');
    expect(is_file($path) ? file_get_contents($path) : '')->toBe('');

    app()->terminate();

    expect(readJsonLines($path))->toHaveCount(1);
});

it('supports custom destination drivers', function (): void {
    $fake = new FakeDestination('memory');
    app(DestinationRegistry::class)->extend('memory', fn (): Destination => $fake);

    useLogward('/tmp/unused.log', [
        'destinations' => ['memory' => ['driver' => 'memory']],
        'channels' => ['production' => ['destinations' => ['memory']]],
    ]);

    Log::channel('secure')->warning('custom');
    app(LogwardChannelFactory::class)->flushAll();

    expect($fake->lines())->toHaveCount(1);
});

it('falls back to the emergency logger instead of crashing on bad config', function (): void {
    useLogward('/tmp/unused.log', ['channels' => ['production' => ['profile' => 'missing']]]);

    Log::channel('secure')->info('still works');
})->throwsNoExceptions();

it('accepts every key in the shipped config file', function (): void {
    $config = require __DIR__.'/../../config/logward.php';

    $settings = (new Logward\Config\ConfigCompiler($config, 'app-key'))->compile(['channel' => 'production']);

    expect($settings->name)->toBe('production');
});
