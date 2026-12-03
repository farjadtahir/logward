<?php

declare(strict_types=1);

use Logward\Destinations\AzureMonitorDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\State\MemoryStore;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function azureConfig(array $overrides = []): array
{
    return array_replace([
        'endpoint' => 'https://my-dce.westeurope-1.ingest.monitor.azure.com/',
        'rule_id' => 'dcr-0123456789abcdef',
        'stream' => 'Custom-LogwardLogs',
        'tenant_id' => 'tenant-1',
        'client_id' => 'client-1',
        'client_secret' => 'top-secret',
    ], $overrides);
}

function tokenResponse(string $token = 'token-1', int $expiresIn = 3599): HttpResponse
{
    return new HttpResponse(200, [], json_encode(['token_type' => 'Bearer', 'expires_in' => $expiresIn, 'access_token' => $token]));
}

it('gets a token with client credentials and posts the batch', function (): void {
    $client = (new FakeHttpClient)->push(tokenResponse(), new HttpResponse(204));
    $azure = AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client));

    $azure->send([jsonLine(1), jsonLine(2)]);

    [$token, $upload] = $client->requests;
    parse_str($token->body, $form);

    expect($token->url)->toBe('https://login.microsoftonline.com/tenant-1/oauth2/v2.0/token')
        ->and($form)->toMatchArray([
            'grant_type' => 'client_credentials',
            'client_id' => 'client-1',
            'client_secret' => 'top-secret',
            'scope' => 'https://monitor.azure.com/.default',
        ])
        ->and($upload->url)->toBe('https://my-dce.westeurope-1.ingest.monitor.azure.com/dataCollectionRules/dcr-0123456789abcdef/streams/Custom-LogwardLogs?api-version=2023-01-01')
        ->and($upload->headers['Authorization'])->toBe('Bearer token-1')
        ->and($upload->headers['x-ms-client-request-id'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(array_column(FakeHttpClient::records($upload), 'message'))->toBe(['event 1', 'event 2']);
});

it('shares one token between processes through the state store', function (): void {
    $state = new MemoryStore;
    $client = (new FakeHttpClient)->push(tokenResponse());

    AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client, $state))->send([jsonLine(1)]);
    AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client, $state))->send([jsonLine(2)]);

    $tokenRequests = array_filter($client->requests, fn (HttpRequest $r): bool => str_contains($r->url, 'oauth2'));

    expect($tokenRequests)->toHaveCount(1)
        ->and($client->requests)->toHaveCount(3);
});

it('refreshes the token once after a 401', function (): void {
    $client = (new FakeHttpClient)->push(tokenResponse('old'), new HttpResponse(401), tokenResponse('new'), new HttpResponse(204));

    AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client))->send([jsonLine(1)]);

    expect(end($client->requests)->headers['Authorization'])->toBe('Bearer new');
});

it('gzips large bodies', function (): void {
    $client = (new FakeHttpClient)->push(tokenResponse());
    $lines = array_map(fn (int $n): string => jsonLine($n, str_repeat('padding ', 20)), range(1, 20));

    AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client))->send($lines);

    $upload = $client->requests[1];

    expect($upload->headers['Content-Encoding'])->toBe('gzip')
        ->and(FakeHttpClient::records($upload))->toHaveCount(20);
});

it('splits a batch over 1 MB into several calls', function (): void {
    $client = (new FakeHttpClient)->push(tokenResponse());
    $lines = array_map(fn (int $n): string => jsonLine($n, str_repeat('x', 2000)), range(1, 1000));

    AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client))->send($lines);

    $uploads = array_slice($client->requests, 1);
    $sent = array_sum(array_map(fn (HttpRequest $r): int => count(FakeHttpClient::records($r)), $uploads));

    expect(count($uploads))->toBeGreaterThan(1)
        ->and($sent)->toBe(1000);

    foreach ($uploads as $upload) {
        expect(strlen((string) gzdecode($upload->body)))->toBeLessThanOrEqual(1_000_000);
    }
});

it('uses the App Service managed identity endpoint when present', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], json_encode(['access_token' => 'mi-token', 'expires_on' => (string) (time() + 3600)])));
    $http = fakeHttp($client, env: ['IDENTITY_ENDPOINT' => 'http://127.0.0.1:41000/msi/token', 'IDENTITY_HEADER' => 'header-secret']);

    AzureMonitorDestination::fromConfig('azure', azureConfig(['auth' => 'managed_identity', 'client_id' => 'uami-1']), $http)->send([jsonLine(1)]);

    $token = $client->requests[0];

    expect($token->method)->toBe('GET')
        ->and($token->url)->toStartWith('http://127.0.0.1:41000/msi/token?api-version=2019-08-01')
        ->and($token->url)->toContain('resource=https%3A%2F%2Fmonitor.azure.com')
        ->and($token->url)->toContain('client_id=uami-1')
        ->and($token->headers['X-IDENTITY-HEADER'])->toBe('header-secret')
        ->and($client->requests[1]->headers['Authorization'])->toBe('Bearer mi-token');
});

it('falls back to IMDS for managed identity on virtual machines', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], json_encode(['access_token' => 'vm-token', 'expires_in' => '3599'])));

    AzureMonitorDestination::fromConfig('azure', azureConfig(['auth' => 'managed_identity', 'client_id' => null]), fakeHttp($client))->send([jsonLine(1)]);

    $token = $client->requests[0];

    expect($token->url)->toStartWith('http://169.254.169.254/metadata/identity/oauth2/token?api-version=2018-02-01')
        ->and($token->headers['Metadata'])->toBe('true')
        ->and($token->bypassProxy)->toBeTrue();
});

it('reports token failures as destination failures', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(400, [], '{"error":"invalid_client"}'));

    expect(fn () => AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client))->send([jsonLine(1)]))
        ->toThrow(DestinationException::class, 'could not get an Azure access token');
});

it('validates its config', function (array $overrides, string $message): void {
    expect(fn () => AzureMonitorDestination::fromConfig('azure', azureConfig($overrides), fakeHttp(new FakeHttpClient)))
        ->toThrow(ConfigurationException::class, $message);
})->with([
    'no endpoint' => [['endpoint' => null], 'destinations.azure.endpoint'],
    'http endpoint' => [['endpoint' => 'http://dce.example.com'], 'must use https://'],
    'bad stream' => [['stream' => 'Custom/../x'], 'destinations.azure.stream'],
    'bad auth' => [['auth' => 'password'], 'destinations.azure.auth'],
    'no secret' => [['client_secret' => null], 'destinations.azure.client_secret'],
]);

it('keeps secrets and tokens out of debug output', function (): void {
    $client = (new FakeHttpClient)->push(tokenResponse('bearer-value'));
    $azure = AzureMonitorDestination::fromConfig('azure', azureConfig(), fakeHttp($client));
    $azure->send([jsonLine(1)]);

    $datadog = Logward\Destinations\DatadogDestination::fromConfig('datadog', ['api_key' => 'dd-key'], fakeHttp(new FakeHttpClient));

    expect(print_r($azure, true))->not->toContain('top-secret')->not->toContain('bearer-value')
        ->and(print_r($datadog, true))->not->toContain('dd-key');
});
