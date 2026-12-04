<?php

declare(strict_types=1);

use Logward\Destinations\SplunkDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * @param  array<string, mixed>  $overrides
 */
function splunkDestination(FakeHttpClient $client, array $overrides = []): SplunkDestination
{
    return SplunkDestination::fromConfig('splunk', array_replace([
        'url' => 'https://splunk.example.com:8088',
        'token' => 'hec-token',
        'host' => 'web-1',
        'index' => 'main',
        'retry' => ['attempts' => 1],
    ], $overrides), fakeHttp($client));
}

/**
 * The events of a HEC request. Events are concatenated objects that all
 * start with the host key, which makes them easy to split in a test.
 *
 * @return list<array<string, mixed>>
 */
function splunkEvents(HttpRequest $request): array
{
    $body = ($request->headers['Content-Encoding'] ?? null) === 'gzip' ? (string) gzdecode($request->body) : $request->body;

    return json_decode('['.str_replace('}{"host"', '},{"host"', $body).']', true, flags: JSON_THROW_ON_ERROR);
}

function hecError(int $code, int $eventNumber, string $text = 'Invalid data format'): HttpResponse
{
    return new HttpResponse(400, [], (string) json_encode(['text' => $text, 'code' => $code, 'invalid-event-number' => $eventNumber]));
}

it('posts concatenated events with metadata and the record time', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], '{"text":"Success","code":0}'));

    splunkDestination($client)->send([jsonLine(1), jsonLine(2)]);

    $request = $client->requests[0];
    $events = splunkEvents($request);

    expect($request->url)->toBe('https://splunk.example.com:8088/services/collector/event')
        ->and($request->headers['Authorization'])->toBe('Splunk hec-token')
        ->and($events)->toHaveCount(2)
        ->and($events[0])->toBe([
            'host' => 'web-1',
            'source' => 'laravel',
            'sourcetype' => '_json',
            'index' => 'main',
            'time' => 1796378400.0,
            'event' => json_decode(jsonLine(1), true),
        ]);
});

it('sends listed extra fields as indexed fields', function (): void {
    $client = new FakeHttpClient;
    $line = json_encode(['timestamp' => '2026-12-04T10:00:00.250+00:00', 'level' => 'info', 'channel' => 'test', 'message' => 'x', 'extra' => ['request_id' => 'req-1', 'route' => 'orders.show']])."\n";

    splunkDestination($client, ['indexed_fields' => 'request_id'])->send([$line]);

    $event = splunkEvents($client->requests[0])[0];

    expect($event['fields'])->toBe(['request_id' => 'req-1'])
        ->and($event['time'])->toBe(1796378400.25);
});

it('sets aside one bad event and sends the ones after it again', function (): void {
    $client = (new FakeHttpClient)->push(hecError(6, 1), new HttpResponse(200, [], '{"text":"Success","code":0}'));
    $lines = [jsonLine(1), jsonLine(2), jsonLine(3), jsonLine(4)];

    try {
        splunkDestination($client)->send($lines);
        $this->fail('Expected the bad event to be reported.');
    } catch (DestinationException $error) {
        expect($error->failedLines())->toBe([jsonLine(2)])
            ->and($error->isRejected())->toBeTrue()
            ->and($client->requests)->toHaveCount(2)
            ->and(array_column(array_column(splunkEvents($client->requests[1]), 'event'), 'message'))->toBe(['event 3', 'event 4']);
    }
});

it('refuses the whole batch for an error that concerns every event', function (): void {
    $client = (new FakeHttpClient)->push(hecError(7, 0, 'Incorrect index'));

    expect(fn () => splunkDestination($client)->send([jsonLine(1), jsonLine(2)]))
        ->toThrow(DestinationException::class, 'Incorrect index');

    expect($client->requests)->toHaveCount(1);
});

it('stops splitting after ten bad events and refuses the rest', function (): void {
    $client = (new FakeHttpClient)->always(hecError(6, 0));
    $lines = array_map(jsonLine(...), range(1, 15));

    try {
        splunkDestination($client)->send($lines);
        $this->fail('Expected a failure.');
    } catch (DestinationException $error) {
        expect($client->requests)->toHaveCount(11)
            ->and($error->failedLines())->toBe($lines);
    }
});

it('trusts a private CA bundle when given one', function (): void {
    $client = new FakeHttpClient;
    $bundle = logwardTempDir().'/ca.pem';
    file_put_contents($bundle, "-----BEGIN CERTIFICATE-----\n");

    splunkDestination($client, ['ca_file' => $bundle])->send([jsonLine(1)]);

    expect($client->requests[0]->caFile)->toBe($bundle);
});

it('rejects invalid config', function (array $overrides, string $message): void {
    expect(fn () => splunkDestination(new FakeHttpClient, $overrides))->toThrow(ConfigurationException::class, $message);
})->with([
    'missing token' => [['token' => null], 'destinations.splunk.token'],
    'missing CA bundle' => [['ca_file' => '/nonexistent/ca.pem'], 'destinations.splunk.ca_file'],
    'plain http' => [['url' => 'http://splunk:8088'], 'allow_http'],
    'unknown key' => [['sourcetypes' => 'x'], 'sourcetypes'],
]);
