<?php

declare(strict_types=1);

use Logward\Destinations\DatadogDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function datadogConfig(array $overrides = []): array
{
    return array_replace([
        'api_key' => 'dd-key',
        'site' => 'datadoghq.eu',
        'service' => 'shop',
        'tags' => 'env:production,team:payments',
        'hostname' => 'web-1',
    ], $overrides);
}

it('posts gzipped records with reserved attributes to the regional intake', function (): void {
    $client = new FakeHttpClient;
    $lines = array_map(fn (int $n): string => jsonLine($n, str_repeat('padding ', 20)), range(1, 10));

    DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send($lines);

    $request = $client->requests[0];
    $records = FakeHttpClient::records($request);

    expect($request->url)->toBe('https://http-intake.logs.datadoghq.eu/api/v2/logs')
        ->and($request->headers['DD-API-KEY'])->toBe('dd-key')
        ->and($request->headers['Content-Encoding'])->toBe('gzip')
        ->and($records)->toHaveCount(10)
        ->and($records[0])->toMatchArray([
            'ddsource' => 'laravel',
            'service' => 'shop',
            'hostname' => 'web-1',
            'ddtags' => 'env:production,team:payments',
            'level' => 'info',
        ])
        ->and($records[0]['message'])->toStartWith('padding');
});

it('sends at most 1000 logs per request', function (): void {
    $client = new FakeHttpClient;

    DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send(array_map(jsonLine(...), range(1, 2500)));

    expect(array_map(fn (HttpRequest $r): int => count(FakeHttpClient::records($r)), $client->requests))->toBe([1000, 1000, 500]);
});

it('splits a batch in half on 413 and keeps going', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(413));

    DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send(array_map(jsonLine(...), range(1, 10)));

    expect(array_map(fn (HttpRequest $r): int => count(FakeHttpClient::records($r)), $client->requests))->toBe([10, 5, 5]);
});

it('reports only the undelivered lines after a partial failure', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(202))->always(new HttpResponse(503));
    $lines = array_map(jsonLine(...), range(1, 2500));

    try {
        DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send($lines);
        $this->fail('Expected a DestinationException.');
    } catch (DestinationException $error) {
        expect($error->failedLines())->toBe(array_slice($lines, 1000))
            ->and($error->isRetryable())->toBeTrue();
    }
});

it('validates the site', function (): void {
    expect(fn () => DatadogDestination::fromConfig('datadog', datadogConfig(['site' => 'evil.com/x?']), fakeHttp(new FakeHttpClient)))
        ->toThrow(ConfigurationException::class, 'destinations.datadog.site');
});

it('requires an API key', function (): void {
    expect(fn () => DatadogDestination::fromConfig('datadog', datadogConfig(['api_key' => null]), fakeHttp(new FakeHttpClient)))
        ->toThrow(ConfigurationException::class, 'destinations.datadog.api_key');
});

it('keeps sending the other chunks when one is refused', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(202), new HttpResponse(400, [], '{"error":"bad"}'));
    $lines = array_map(jsonLine(...), range(1, 2500));

    try {
        DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send($lines);
        $this->fail('Expected a DestinationException.');
    } catch (DestinationException $error) {
        expect($error->isRejected())->toBeTrue()
            ->and($error->failedLines())->toBe(array_slice($lines, 1000, 1000))
            ->and($client->requests)->toHaveCount(3);
    }
});

it('adds Datadog trace ids for records with an OpenTelemetry trace id', function (): void {
    $client = new FakeHttpClient;
    $traced = json_encode([
        'level' => 'info',
        'message' => 'traced',
        'extra' => ['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'span_id' => '00f067aa0ba902b7'],
    ])."\n";
    $headerOnly = json_encode(['level' => 'info', 'message' => 'from header', 'extra' => ['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736', 'parent_span_id' => '00f067aa0ba902b7']])."\n";
    $userContext = json_encode(['level' => 'info', 'message' => 'not ours', 'context' => ['trace_id' => '4bf92f3577b34da6a3ce929d0e0e4736']])."\n";

    DatadogDestination::fromConfig('datadog', datadogConfig(), fakeHttp($client))->send([$traced, $headerOnly, $userContext, jsonLine(4)]);

    $records = FakeHttpClient::records($client->requests[0]);

    expect($records[0]['dd'])->toBe(['trace_id' => '11803532876627986230', 'span_id' => '67667974448284343'])
        ->and($records[0]['service'])->toBe('shop')
        ->and($records[0]['extra']['trace_id'])->toBe('4bf92f3577b34da6a3ce929d0e0e4736')
        ->and($records[1]['dd'])->toBe(['trace_id' => '11803532876627986230'])
        ->and($records[2])->not->toHaveKey('dd')
        ->and($records[3])->not->toHaveKey('dd');
});

it('converts the low 64 bits of a trace id to an unsigned decimal', function (string $traceId, string $expected): void {
    $line = json_encode(['message' => 'x', 'extra' => ['trace_id' => $traceId]])."\n";

    expect(DatadogDestination::traceFields($line))->toBe('"dd":{"trace_id":"'.$expected.'"},');
})->with([
    'top bit set' => ['0000000000000000ffffffffffffffff', '18446744073709551615'],
    'small' => ['ffffffffffffffff0000000000000001', '1'],
    'just past signed range' => ['00000000000000008000000000000000', '9223372036854775808'],
]);
