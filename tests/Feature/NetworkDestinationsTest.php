<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Logward\Channel\LogwardChannelFactory;
use Logward\Contracts\StateStore;
use Logward\Destinations\DestinationRegistry;
use Logward\Exceptions\ConfigurationException;
use Logward\State\CacheStore;
use Logward\State\MemoryStore;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpResponse;

/**
 * Point a "secure" channel at the Datadog destination, backed by a fake client.
 */
function useDatadog(FakeHttpClient $client, ?string $fallbackPath = null): void
{
    config()->set('logward', logwardConfig('/tmp/unused.log', [
        'destinations' => ['datadog' => ['driver' => 'datadog', 'api_key' => 'dd-key', 'service' => 'shop']],
        'channels' => ['production' => [
            'destinations' => ['datadog'],
            'fallback' => $fallbackPath === null ? false : ['path' => $fallbackPath],
        ]],
    ]));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production']);

    app()->instance(DestinationRegistry::class, new DestinationRegistry(fakeHttp($client)));
}

it('ships redacted records to a network destination', function (): void {
    $client = new FakeHttpClient;
    useDatadog($client);

    Log::channel('secure')->error('Payment failed for jane@example.com', ['password' => 'hunter2']);
    app(LogwardChannelFactory::class)->flushAll();

    $record = FakeHttpClient::records($client->requests[0])[0];

    expect($record['message'])->toBe('Payment failed for [REDACTED]')
        ->and($record['context']['password'])->toBe('[REDACTED]')
        ->and($record['service'])->toBe('shop')
        ->and($record['level'])->toBe('error');
});

it('keeps failed batches in the fallback file without breaking the app', function (): void {
    $fallback = logwardTempDir().'/fallback.log';
    $client = (new FakeHttpClient)->always(new HttpResponse(503));
    useDatadog($client, $fallback);

    Log::channel('secure')->info('first');
    Log::channel('secure')->info('second');
    app(LogwardChannelFactory::class)->flushAll();

    $lines = array_filter(explode("\n", (string) file_get_contents($fallback)));

    expect($lines)->toHaveCount(2)
        ->and(json_decode(array_values($lines)[1], true)['message'])->toBe('second');
});

it('shares state through the default cache store', function (): void {
    expect(app(StateStore::class))->toBeInstanceOf(CacheStore::class);
});

it('keeps state in memory when asked', function (): void {
    config()->set('logward.state_store', 'memory');

    expect(app(StateStore::class))->toBeInstanceOf(MemoryStore::class);
});

it('reports an unknown state store', function (): void {
    config()->set('logward.state_store', 'missing-store');

    expect(fn () => app(StateStore::class))->toThrow(ConfigurationException::class, 'missing-store');
});

it('registers every network driver', function (): void {
    $registry = app(DestinationRegistry::class);

    expect($registry->has('azure_monitor'))->toBeTrue()
        ->and($registry->has('datadog'))->toBeTrue()
        ->and($registry->has('http'))->toBeTrue();
});
