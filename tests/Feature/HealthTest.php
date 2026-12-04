<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Logward\Contracts\StateStore;
use Logward\Delivery\SpoolDestination;
use Logward\Destinations\DestinationRegistry;
use Logward\Tests\Fakes\FakeHttpClient;

/**
 * A spooled Datadog channel with temp spool and fallback paths.
 *
 * @return array{spool: string, fallback: string}
 */
function useHealthChannel(): array
{
    $directory = logwardTempDir();

    config()->set('logward', logwardConfig('/tmp/unused.log', [
        'destinations' => ['datadog' => ['driver' => 'datadog', 'api_key' => 'dd-key']],
        'channels' => ['production' => [
            'destinations' => ['datadog'],
            'delivery' => 'spool',
            'fallback' => ['path' => $directory.'/fallback-{destination}.log'],
        ]],
        'spool' => ['path' => $directory.'/spool', 'min_free_mb' => 0],
        'state_store' => 'memory',
    ]));

    app()->instance(DestinationRegistry::class, new DestinationRegistry(fakeHttp(new FakeHttpClient)));

    return ['spool' => $directory.'/spool/production/datadog', 'fallback' => $directory.'/fallback-datadog.log'];
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function runHealth(array $options = []): array
{
    $code = Artisan::call('logward:health', $options);

    return [$code, Artisan::output()];
}

it('passes when everything flows', function (): void {
    useHealthChannel();

    [$code, $output] = runHealth();

    expect($code)->toBe(0)
        ->and($output)->toContain('All Logward destinations are healthy.');
});

it('fails while a destination is paused by its circuit breaker', function (): void {
    useHealthChannel();
    app(StateStore::class)->put('circuit:datadog:open_until', (string) (microtime(true) + 30), 30);

    [$code, $output] = runHealth();

    expect($code)->toBe(1)
        ->and($output)->toContain('paused after repeated failures');
});

it('fails when the oldest spooled batch has waited too long', function (): void {
    ['spool' => $spool] = useHealthChannel();
    mkdir($spool, 0775, true);
    $old = sprintf('%017d-%07d-%s%s', (int) ((microtime(true) - 1200) * 1_000_000), 1, 'abcd1234', SpoolDestination::EXTENSION);
    file_put_contents($spool.'/'.$old, jsonLine(1));

    [$code, $output] = runHealth(['--max-spool-age' => 600]);

    expect($code)->toBe(1)
        ->and($output)->toContain('is logward:ship running?');
});

it('warns about fallback files, and fails on them when asked', function (): void {
    ['fallback' => $fallback] = useHealthChannel();
    file_put_contents($fallback, jsonLine(1));

    [$warnCode, $warnOutput] = runHealth(['--json' => true]);
    [$failCode] = runHealth(['--fail-on-fallback' => true]);

    $result = json_decode($warnOutput, true, flags: JSON_THROW_ON_ERROR);

    expect($warnCode)->toBe(0)
        ->and($result['status'])->toBe('warn')
        ->and($result['checks'][0])->toMatchArray(['status' => 'warn', 'channel' => 'production', 'destination' => 'datadog', 'check' => 'fallback'])
        ->and($failCode)->toBe(1);
});

it('fails for a channel that does not exist', function (): void {
    useHealthChannel();

    [$code, $output] = runHealth(['--channel' => ['nope']]);

    expect($code)->toBe(1)
        ->and($output)->toContain('no such channel');
});
