<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Logward\Channel\LogwardChannelFactory;
use Logward\Contracts\StateStore;
use Logward\Destinations\CloudWatchDestination;
use Logward\Destinations\DestinationRegistry;
use Logward\Destinations\ElasticsearchDestination;
use Logward\Destinations\LokiDestination;
use Logward\Destinations\SplunkDestination;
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
        ->and($registry->has('cloudwatch'))->toBeTrue()
        ->and($registry->has('datadog'))->toBeTrue()
        ->and($registry->has('elasticsearch'))->toBeTrue()
        ->and($registry->has('opensearch'))->toBeTrue()
        ->and($registry->has('splunk'))->toBeTrue()
        ->and($registry->has('loki'))->toBeTrue()
        ->and($registry->has('http'))->toBeTrue();
});

it('builds Loki from the shipped config once a URL is set', function (): void {
    $config = (require __DIR__.'/../../config/logward.php')['destinations']['loki'];
    $config['url'] = 'https://logs-prod-012.grafana.net';
    $client = new FakeHttpClient;

    LokiDestination::fromConfig('loki', $config, fakeHttp($client))->send([jsonLine(1)]);

    expect($client->requests[0]->url)->toBe('https://logs-prod-012.grafana.net/loki/api/v1/push');
});

it('builds Elasticsearch from the shipped config once a URL is set', function (): void {
    $config = (require __DIR__.'/../../config/logward.php')['destinations']['elasticsearch'];
    $config['url'] = 'https://search.example.com';
    $client = new FakeHttpClient;

    ElasticsearchDestination::fromConfig('elasticsearch', $config, fakeHttp($client))->send([jsonLine(1)]);

    expect($client->requests[0]->url)->toStartWith('https://search.example.com/logs-laravel-default/_bulk?');
});

it('builds Splunk from the shipped config once a URL and token are set', function (): void {
    $config = (require __DIR__.'/../../config/logward.php')['destinations']['splunk'];
    $config['url'] = 'https://splunk.example.com:8088';
    $config['token'] = 'hec-token';
    $client = new FakeHttpClient;

    SplunkDestination::fromConfig('splunk', $config, fakeHttp($client))->send([jsonLine(1)]);

    expect($client->requests[0]->url)->toBe('https://splunk.example.com:8088/services/collector/event');
});

it('builds CloudWatch from the shipped config once a region, group and keys are set', function (): void {
    $config = (require __DIR__.'/../../config/logward.php')['destinations']['cloudwatch'];
    $config = array_replace($config, ['region' => 'eu-west-1', 'group' => '/laravel/shop', 'key' => 'AKIDEXAMPLE', 'secret' => 'secret']);
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], '{}'));

    CloudWatchDestination::fromConfig('cloudwatch', $config, fakeHttp($client))->send([jsonLine(1)]);

    expect($client->requests[0]->url)->toBe('https://logs.eu-west-1.amazonaws.com/')
        ->and($client->requests[0]->headers['X-Amz-Target'])->toBe('Logs_20140328.PutLogEvents');
});
