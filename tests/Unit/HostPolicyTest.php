<?php

declare(strict_types=1);

use Logward\Exceptions\ConfigurationException;
use Logward\Transport\HostPolicy;

it('accepts https and local http', function (string $url): void {
    (new HostPolicy)->assertAllowed($url, 'destinations.x.url');

    expect(true)->toBeTrue();
})->with(['https://logs.example.com/ingest', 'http://localhost:8080/logs', 'http://127.0.0.1/logs']);

it('rejects unsafe URLs', function (string $url, string $message): void {
    expect(fn () => (new HostPolicy)->assertAllowed($url, 'destinations.x.url'))
        ->toThrow(ConfigurationException::class, $message);
})->with([
    'plain http' => ['http://logs.example.com', 'must use https://'],
    'credentials' => ['https://user:pass@logs.example.com', 'user name or password'],
    'not a url' => ['logs.example.com', 'full https:// URL'],
]);

it('enforces the allow list with wildcard subdomains', function (): void {
    $policy = HostPolicy::allowing(['*.ingest.monitor.azure.com', 'http-intake.logs.datadoghq.eu']);

    $policy->assertAllowed('https://my-dce.westeurope-1.ingest.monitor.azure.com', 'x');
    $policy->assertAllowed('https://HTTP-INTAKE.logs.datadoghq.eu/api/v2/logs', 'x');

    expect(fn () => $policy->assertAllowed('https://evil.example.com', 'x'))
        ->toThrow(ConfigurationException::class, 'not in logward.allowed_hosts')
        ->and(fn () => $policy->assertAllowed('https://ingest.monitor.azure.com.evil.com', 'x'))
        ->toThrow(ConfigurationException::class);
});
