<?php

declare(strict_types=1);

use Logward\Destinations\LokiDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;

/**
 * @param  array<string, mixed>  $overrides
 */
function lokiDestination(FakeHttpClient $client, array $overrides = []): LokiDestination
{
    return LokiDestination::fromConfig('loki', array_replace([
        'url' => 'https://loki.example.com:3100',
        'labels' => ['app' => 'shop', 'env' => 'production'],
    ], $overrides), fakeHttp($client));
}

/**
 * @return array<string, mixed>
 */
function lokiBody(HttpRequest $request): array
{
    $body = ($request->headers['Content-Encoding'] ?? null) === 'gzip' ? (string) gzdecode($request->body) : $request->body;

    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

function lokiLine(string $level, string $message, array $extra = [], string $timestamp = '2026-12-04T10:00:00.123+00:00'): string
{
    $record = ['timestamp' => $timestamp, 'level' => $level, 'channel' => 'production', 'message' => $message];

    if ($extra !== []) {
        $record['extra'] = $extra;
    }

    return json_encode($record)."\n";
}

it('pushes lines unchanged, grouped into streams by label', function (): void {
    $client = new FakeHttpClient;
    $lines = [lokiLine('info', 'first'), lokiLine('error', 'boom'), lokiLine('info', 'second')];

    lokiDestination($client)->send($lines);

    $request = $client->requests[0];
    $streams = lokiBody($request)['streams'];

    expect($request->url)->toBe('https://loki.example.com:3100/loki/api/v1/push')
        ->and($request->headers['Content-Type'])->toBe('application/json')
        ->and($streams)->toHaveCount(2)
        ->and($streams[0]['stream'])->toBe(['app' => 'shop', 'env' => 'production', 'level' => 'info', 'channel' => 'production'])
        ->and($streams[0]['values'])->toBe([
            ['1796378400123000000', rtrim($lines[0])],
            ['1796378400123000000', rtrim($lines[2])],
        ])
        ->and($streams[1]['stream']['level'])->toBe('error');
});

it('converts timestamps with an offset to nanoseconds in UTC', function (): void {
    $client = new FakeHttpClient;

    lokiDestination($client)->send([lokiLine('info', 'x', timestamp: '2026-12-04T12:30:00.500+02:30')]);

    expect(lokiBody($client->requests[0])['streams'][0]['values'][0][0])->toBe('1796378400500000000');
});

it('sends listed extra fields as structured metadata', function (): void {
    $client = new FakeHttpClient;
    $traced = lokiLine('info', 'traced', ['request_id' => 'req-1', 'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'user_id' => 7, 'nested' => ['a' => 1]]);

    lokiDestination($client, ['structured_metadata' => 'request_id,trace_id,user_id,nested,missing'])
        ->send([$traced, lokiLine('info', 'plain')]);

    $values = lokiBody($client->requests[0])['streams'][0]['values'];

    expect($values[0][2])->toBe(['request_id' => 'req-1', 'trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'user_id' => '7'])
        ->and($values[1])->toHaveCount(2);
});

it('labels lines it cannot read as unknown, at the current time', function (): void {
    $client = new FakeHttpClient;
    $before = (int) (microtime(true) * 1e9);

    lokiDestination($client)->send(['{"_enc":{"v":1}}'."\n"]);

    $stream = lokiBody($client->requests[0])['streams'][0];

    expect($stream['stream']['level'])->toBe('unknown')
        ->and((int) $stream['values'][0][0])->toBeGreaterThanOrEqual($before - 1_000_000)
        ->and(strlen($stream['values'][0][0]))->toBe(19);
});

it('can use fixed labels only', function (): void {
    $client = new FakeHttpClient;

    lokiDestination($client, ['dynamic_labels' => []])->send([lokiLine('info', 'a'), lokiLine('error', 'b')]);

    $streams = lokiBody($client->requests[0])['streams'];

    expect($streams)->toHaveCount(1)
        ->and($streams[0]['stream'])->toBe(['app' => 'shop', 'env' => 'production'])
        ->and($streams[0]['values'])->toHaveCount(2);
});

it('authenticates with basic auth, a token, or a tenant header', function (): void {
    $basic = new FakeHttpClient;
    $bearer = new FakeHttpClient;

    lokiDestination($basic, ['username' => '123456', 'password' => 'glc_token', 'tenant' => 'team-a'])->send([lokiLine('info', 'x')]);
    lokiDestination($bearer, ['token' => 'abc'])->send([lokiLine('info', 'x')]);

    expect($basic->requests[0]->headers['Authorization'])->toBe('Basic '.base64_encode('123456:glc_token'))
        ->and($basic->requests[0]->headers['X-Scope-OrgID'])->toBe('team-a')
        ->and($bearer->requests[0]->headers['Authorization'])->toBe('Bearer abc')
        ->and($bearer->requests[0]->headers)->not->toHaveKey('X-Scope-OrgID');
});

it('gzips larger pushes and keeps the full push path', function (): void {
    $client = new FakeHttpClient;
    $lines = array_map(fn (int $n): string => lokiLine('info', str_repeat('padding ', 20).$n), range(1, 20));

    lokiDestination($client, ['url' => 'https://logs-prod-012.grafana.net/loki/api/v1/push/'])->send($lines);

    expect($client->requests[0]->url)->toBe('https://logs-prod-012.grafana.net/loki/api/v1/push')
        ->and($client->requests[0]->headers['Content-Encoding'])->toBe('gzip')
        ->and(lokiBody($client->requests[0])['streams'][0]['values'])->toHaveCount(20);
});

it('accepts plain http only when allowed', function (): void {
    $client = new FakeHttpClient;

    lokiDestination($client, ['url' => 'http://loki:3100', 'allow_http' => true])->send([lokiLine('info', 'x')]);

    expect($client->requests[0]->url)->toBe('http://loki:3100/loki/api/v1/push')
        ->and(fn () => lokiDestination(new FakeHttpClient, ['url' => 'http://loki:3100']))
        ->toThrow(ConfigurationException::class, 'allow_http');
});

it('rejects invalid config', function (array $overrides, string $message): void {
    expect(fn () => lokiDestination(new FakeHttpClient, $overrides))->toThrow(ConfigurationException::class, $message);
})->with([
    'bad label name' => [['labels' => ['service-name' => 'shop']], 'destinations.loki.labels.service-name'],
    'unknown dynamic label' => [['dynamic_labels' => ['level', 'message']], 'destinations.loki.dynamic_labels'],
    'label both fixed and dynamic' => [['labels' => ['level' => 'x']], 'destinations.loki.labels.level'],
    'no labels at all' => [['labels' => [], 'dynamic_labels' => []], 'at least one label'],
    'token and basic auth' => [['token' => 'a', 'username' => 'b'], 'destinations.loki.token'],
    'bad tenant' => [['tenant' => "a\nb"], 'destinations.loki.tenant'],
    'unknown key' => [['lables' => []], 'lables'],
]);
