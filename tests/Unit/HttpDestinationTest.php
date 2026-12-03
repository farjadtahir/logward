<?php

declare(strict_types=1);

use Logward\Destinations\HttpDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Tests\Fakes\FakeHttpClient;

it('posts NDJSON with custom headers', function (): void {
    $client = new FakeHttpClient;

    HttpDestination::fromConfig('http', ['url' => 'https://collector.example.com/logs', 'headers' => ['X-Team' => 'payments']], fakeHttp($client))
        ->send([jsonLine(1), jsonLine(2)]);

    $request = $client->requests[0];

    expect($request->headers['Content-Type'])->toBe('application/x-ndjson')
        ->and($request->headers['X-Team'])->toBe('payments')
        ->and($request->body)->toBe(jsonLine(1).jsonLine(2));
});

it('posts a JSON array when asked', function (): void {
    $client = new FakeHttpClient;

    HttpDestination::fromConfig('http', ['url' => 'https://collector.example.com/logs', 'format' => 'json'], fakeHttp($client))
        ->send([jsonLine(1), jsonLine(2)]);

    expect($client->requests[0]->headers['Content-Type'])->toBe('application/json')
        ->and(FakeHttpClient::records($client->requests[0]))->toHaveCount(2);
});

it('signs the exact body it sends', function (): void {
    $client = new FakeHttpClient;
    $config = ['url' => 'https://collector.example.com/logs', 'signing_secret' => 'shh', 'compress' => true];
    $lines = array_map(fn (int $n): string => jsonLine($n, str_repeat('padding ', 20)), range(1, 20));

    HttpDestination::fromConfig('http', $config, fakeHttp($client))->send($lines);

    $request = $client->requests[0];
    $timestamp = $request->headers['X-Logward-Timestamp'];
    $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body, 'shh');

    expect($request->headers['Content-Encoding'])->toBe('gzip')
        ->and(hash_equals($expected, $request->headers['X-Logward-Signature']))->toBeTrue()
        ->and(abs((int) $timestamp - time()))->toBeLessThan(5);
});

it('refuses header injection', function (): void {
    $config = ['url' => 'https://collector.example.com/logs', 'headers' => ['X-Team' => "a\r\nX-Evil: 1"]];

    expect(fn () => HttpDestination::fromConfig('http', $config, fakeHttp(new FakeHttpClient)))
        ->toThrow(ConfigurationException::class, 'destinations.http.headers.X-Team');
});

it('respects the host allow list', function (): void {
    expect(fn () => HttpDestination::fromConfig('http', ['url' => 'https://other.example.com'], fakeHttp(new FakeHttpClient, allowedHosts: ['collector.example.com'])))
        ->toThrow(ConfigurationException::class, 'allowed_hosts');
});
