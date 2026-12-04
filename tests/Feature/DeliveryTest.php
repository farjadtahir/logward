<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Logward\Channel\LogwardChannelFactory;
use Logward\Delivery\ShipLogBatch;
use Logward\Delivery\SpoolShipper;
use Logward\Destinations\DestinationRegistry;
use Logward\Security\LineEncrypter;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpResponse;

/**
 * A "secure" channel sending to Datadog through a fake client, with the given
 * delivery mode, a temp spool and a per destination fallback file.
 *
 * @return array{spool: string, fallback: string}
 */
function useDelivery(FakeHttpClient $client, string $delivery, array $channel = []): array
{
    $directory = logwardTempDir();

    config()->set('logward', logwardConfig('/tmp/unused.log', [
        'pii' => ['enabled' => false],
        'destinations' => ['datadog' => ['driver' => 'datadog', 'api_key' => 'dd-key', 'retry' => ['attempts' => 1]]],
        'channels' => ['production' => array_replace([
            'destinations' => ['datadog'],
            'delivery' => $delivery,
            'fallback' => ['path' => $directory.'/fallback-{destination}.log'],
        ], $channel)],
        'spool' => ['path' => $directory.'/spool', 'min_free_mb' => 0],
    ]));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production']);

    app()->instance(DestinationRegistry::class, new DestinationRegistry(fakeHttp($client)));

    return ['spool' => $directory.'/spool/production/datadog', 'fallback' => $directory.'/fallback-datadog.log'];
}

function flushLogward(): void
{
    app(LogwardChannelFactory::class)->flushAll();
}

it('spools batches in the request and ships them with logward:ship', function (): void {
    $client = new FakeHttpClient;
    ['spool' => $spool] = useDelivery($client, 'spool');

    Log::channel('secure')->info('first');
    Log::channel('secure')->info('second');
    flushLogward();

    expect($client->requests)->toBe([])
        ->and(SpoolShipper::pendingFiles($spool))->toHaveCount(1);

    $this->artisan('logward:ship', ['--once' => true])
        ->expectsOutputToContain('[production/datadog] sent 2')
        ->assertSuccessful();

    expect(array_column(FakeHttpClient::records($client->requests[0]), 'message'))->toBe(['first', 'second'])
        ->and(SpoolShipper::pendingFiles($spool))->toBe([]);
});

it('keeps spooled batches while the destination is down', function (): void {
    $client = (new FakeHttpClient)->always(new HttpResponse(503));
    ['spool' => $spool] = useDelivery($client, 'spool');

    Log::channel('secure')->info('waiting');
    flushLogward();

    $this->artisan('logward:ship', ['--once' => true])->expectsOutputToContain('kept 1 for retry')->assertSuccessful();

    expect(SpoolShipper::pendingFiles($spool))->toHaveCount(1);
});

it('says so when no channel spools', function (): void {
    useDelivery(new FakeHttpClient, 'direct');

    $this->artisan('logward:ship', ['--once' => true])->expectsOutputToContain('nothing to ship')->assertSuccessful();
});

it('pushes batches onto the configured queue', function (): void {
    Queue::fake();
    useDelivery(new FakeHttpClient, 'queue', ['queue' => ['connection' => 'redis', 'queue' => 'logs']]);

    Log::channel('secure')->info('queued');
    flushLogward();

    Queue::assertPushedOn('logs', ShipLogBatch::class, function (ShipLogBatch $job): bool {
        return $job->destination === 'datadog'
            && $job->channel === 'production'
            && $job->connection === 'redis'
            && count($job->lines) === 1;
    });
});

it('delivers a queued batch when the worker runs it', function (): void {
    $client = new FakeHttpClient;
    useDelivery($client, 'queue');

    app()->call([new ShipLogBatch('production', 'datadog', [jsonLine(1)], 5), 'handle']);

    expect($client->requests)->toHaveCount(1);
});

it('releases a queued batch with backoff after a temporary failure', function (): void {
    useDelivery((new FakeHttpClient)->always(new HttpResponse(503)), 'queue', ['queue' => ['backoff' => [7, 60]]]);

    $job = (new ShipLogBatch('production', 'datadog', [jsonLine(1)], 5))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(delay: 7);
});

it('queues only the undelivered lines after a partial failure', function (): void {
    Bus::fake();
    $client = (new FakeHttpClient)->push(new HttpResponse(202))->always(new HttpResponse(503));
    useDelivery($client, 'queue');

    $lines = array_map(jsonLine(...), range(1, 1500));
    $job = (new ShipLogBatch('production', 'datadog', $lines, 5))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    Bus::assertDispatched(ShipLogBatch::class, fn (ShipLogBatch $next): bool => $next->lines === array_slice($lines, 1000) && $next->tries === 4);
});

it('sends refused batches and last attempts to the fallback file without throwing', function (): void {
    ['fallback' => $fallback] = useDelivery((new FakeHttpClient)->always(new HttpResponse(400)), 'queue');

    $job = (new ShipLogBatch('production', 'datadog', [jsonLine(1)], 5))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    expect(file_get_contents($fallback))->toBe(jsonLine(1));
});

it('replays a fallback file and keeps the original', function (): void {
    $client = new FakeHttpClient;
    ['fallback' => $fallback] = useDelivery($client, 'direct');
    file_put_contents($fallback, jsonLine(1).jsonLine(2));

    $this->artisan('logward:replay', ['destination' => 'datadog'])
        ->expectsOutputToContain('[production/datadog] sent 2 line(s)')
        ->assertSuccessful();

    expect(is_file($fallback))->toBeFalse()
        ->and(glob($fallback.'.replayed-*'))->toHaveCount(1)
        ->and(FakeHttpClient::records($client->requests[0]))->toHaveCount(2);
});

it('puts lines that still fail during a replay back in the fallback file', function (): void {
    ['fallback' => $fallback] = useDelivery((new FakeHttpClient)->always(new HttpResponse(503)), 'direct');
    file_put_contents($fallback, jsonLine(1).jsonLine(2));

    $this->artisan('logward:replay', ['destination' => 'datadog'])
        ->expectsOutputToContain('2 line(s) could not be sent')
        ->assertFailed();

    expect(file_get_contents($fallback))->toBe(jsonLine(1).jsonLine(2))
        ->and(glob($fallback.'.replayed-*'))->toHaveCount(1);
});

it('replays every destination with --all and deletes the replayed copies', function (): void {
    $client = new FakeHttpClient;
    ['fallback' => $fallback] = useDelivery($client, 'direct');
    file_put_contents($fallback, jsonLine(1).jsonLine(2));

    $this->artisan('logward:replay', ['--all' => true, '--delete-after' => true])
        ->expectsOutputToContain('[production/datadog] sent 2 line(s)')
        ->assertSuccessful();

    expect(glob(dirname($fallback).'/*'))->toBe([])
        ->and(FakeHttpClient::records($client->requests[0]))->toHaveCount(2);
});

it('says so when --all finds nothing to replay', function (): void {
    useDelivery(new FakeHttpClient, 'direct');

    $this->artisan('logward:replay', ['--all' => true])->expectsOutputToContain('No fallback files to replay')->assertSuccessful();
});

it('keeps lines in the fallback file when an automatic replay still fails', function (): void {
    ['fallback' => $fallback] = useDelivery((new FakeHttpClient)->always(new HttpResponse(503)), 'direct');
    file_put_contents($fallback, jsonLine(1));

    $this->artisan('logward:replay', ['--all' => true, '--delete-after' => true])->assertFailed();

    expect(file_get_contents($fallback))->toBe(jsonLine(1))
        ->and(glob($fallback.'.*'))->toBe([]);
});

it('registers the scheduled replay only when enabled', function (): void {
    $replayEvents = function (): array {
        $schedule = app(Illuminate\Console\Scheduling\Schedule::class);

        return array_values(array_filter(
            $schedule->events(),
            fn ($event): bool => str_contains((string) $event->command, 'logward:replay --all --delete-after'),
        ));
    };

    expect($replayEvents())->toBe([]);

    config()->set('logward.replay', ['schedule' => true, 'every_minutes' => 10]);
    app()->forgetInstance(Illuminate\Console\Scheduling\Schedule::class);

    $events = $replayEvents();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('*/10 * * * *');
});

it('encrypts the spool when asked and ships plain records', function (): void {
    $client = new FakeHttpClient;
    ['spool' => $spool] = useDelivery($client, 'spool');
    config()->set('logward.spool.encrypt', true);
    config()->set('logward.security', ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]]);

    Log::channel('secure')->info('payment by jane@example.com');
    flushLogward();

    $files = SpoolShipper::pendingFiles($spool);

    expect($files)->toHaveCount(1)
        ->and($files[0])->toEndWith('.batch.enc')
        ->and(file_get_contents($files[0]))->not->toContain('jane');

    $this->artisan('logward:ship', ['--once' => true])->assertSuccessful();

    expect(FakeHttpClient::records($client->requests[0])[0]['message'])->toBe('payment by jane@example.com');
});

it('counts lines in a dry run without sending', function (): void {
    $client = new FakeHttpClient;
    ['fallback' => $fallback] = useDelivery($client, 'direct');
    file_put_contents($fallback, jsonLine(1).jsonLine(2).jsonLine(3));

    $this->artisan('logward:replay', ['destination' => 'datadog', '--dry-run' => true])
        ->expectsOutputToContain('3 line(s)')
        ->assertSuccessful();

    expect($client->requests)->toBe([]);
});

it('tests every destination of a channel', function (): void {
    $client = new FakeHttpClient;
    useDelivery($client, 'spool');

    $this->artisan('logward:test')->expectsOutputToContain('OK      datadog')->assertSuccessful();

    expect(FakeHttpClient::records($client->requests[0])[0]['message'])->toBe('Logward test record from logward:test');
});

it('reports a failing destination in logward:test', function (): void {
    useDelivery((new FakeHttpClient)->always(new HttpResponse(403, [], 'forbidden')), 'direct');

    $this->artisan('logward:test')->expectsOutputToContain('FAILED  datadog')->assertFailed();
});

it('shows channel status and spool backlog', function (): void {
    useDelivery(new FakeHttpClient, 'spool');

    Log::channel('secure')->info('waiting');
    flushLogward();

    // Check the full output: Laravel 12 and 13 match table output differently in expectsOutputToContain.
    $exitCode = Artisan::call('logward:status');
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('production')
        ->and($output)->toContain('1 batch(es)');
});

it('adds a section to artisan about', function (): void {
    useDelivery(new FakeHttpClient, 'spool');

    $this->artisan('about')->expectsOutputToContain('Logward')->assertSuccessful();
});

it('keeps failed batches encrypted when fallback encryption is on', function (): void {
    ['fallback' => $fallback] = useDelivery((new FakeHttpClient)->always(new HttpResponse(400)), 'direct');
    config()->set('logward.channels.production.fallback.encrypt', true);
    config()->set('logward.security', ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]]);

    Log::channel('secure')->info('card for jane@example.com');
    flushLogward();

    expect(is_file($fallback))->toBeFalse()
        ->and(file_get_contents($fallback.'.enc'))->toContain('"_enc"')
        ->not->toContain('jane');
});

it('replays encrypted fallback files and sends plain records', function (): void {
    $client = new FakeHttpClient;
    ['fallback' => $fallback] = useDelivery($client, 'direct');
    config()->set('logward.security', ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]]);
    $encrypter = new LineEncrypter(testKeyRing());
    file_put_contents($fallback.'.enc', $encrypter->transform(jsonLine(1)).$encrypter->transform(jsonLine(2)));

    $this->artisan('logward:replay', ['destination' => 'datadog', '--delete-after' => true])
        ->expectsOutputToContain('[production/datadog] sent 2 line(s)')
        ->assertSuccessful();

    expect(array_column(FakeHttpClient::records($client->requests[0]), 'message'))->toBe(['event 1', 'event 2'])
        ->and(glob(dirname($fallback).'/*'))->toBe([]);
});

it('puts lines that still fail back encrypted', function (): void {
    ['fallback' => $fallback] = useDelivery((new FakeHttpClient)->always(new HttpResponse(503)), 'direct');
    config()->set('logward.security', ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]]);
    $encrypter = new LineEncrypter(testKeyRing());
    file_put_contents($fallback.'.enc', $encrypter->transform(jsonLine(1)));

    $this->artisan('logward:replay', ['destination' => 'datadog'])->assertFailed();

    $stored = file($fallback.'.enc');

    expect(is_file($fallback))->toBeFalse()
        ->and($stored)->toHaveCount(1)
        ->and($encrypter->decrypt($stored[0])."\n")->toBe(jsonLine(1));
});

it('sets aside lines that cannot be decrypted and sends the rest', function (): void {
    $client = new FakeHttpClient;
    ['fallback' => $fallback] = useDelivery($client, 'direct');
    config()->set('logward.security', ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]]);
    $foreign = (new LineEncrypter(testKeyRing('k9', 'z')))->transform(jsonLine(1));
    file_put_contents($fallback.'.enc', $foreign.(new LineEncrypter(testKeyRing()))->transform(jsonLine(2)));

    $this->artisan('logward:replay', ['destination' => 'datadog'])
        ->expectsOutputToContain('1 line(s) could not be decrypted')
        ->assertFailed();

    expect(array_column(FakeHttpClient::records($client->requests[0]), 'message'))->toBe(['event 2'])
        ->and(file_get_contents($fallback.'.enc.undecryptable'))->toBe($foreign);
});
