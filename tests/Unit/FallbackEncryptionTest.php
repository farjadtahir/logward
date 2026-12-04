<?php

declare(strict_types=1);

use Logward\Config\ConfigCompiler;
use Logward\Exceptions\ConfigurationException;
use Logward\Security\LineEncrypter;
use Logward\Support\FallbackWriter;

it('writes encrypted fallback lines to a separate .enc file', function (): void {
    $directory = logwardTempDir();
    $notices = [];
    $writer = new FallbackWriter(
        $directory.'/fallback-{destination}.log',
        function (string $message) use (&$notices): void {
            $notices[] = $message;
        },
        new LineEncrypter(testKeyRing()),
    );

    $writer->write([jsonLine(1), jsonLine(2)], 'datadog', new RuntimeException('down'));

    $stored = file($directory.'/fallback-datadog.log.enc');
    $decrypter = new LineEncrypter(testKeyRing());

    expect(is_file($directory.'/fallback-datadog.log'))->toBeFalse()
        ->and($stored)->toHaveCount(2)
        ->and(LineEncrypter::isEncrypted($stored[0]))->toBeTrue()
        ->and($decrypter->decrypt($stored[0])."\n")->toBe(jsonLine(1))
        ->and($decrypter->decrypt($stored[1])."\n")->toBe(jsonLine(2))
        ->and($notices[0])->toContain('written to '.$directory.'/fallback-datadog.log.enc');
});

it('compiles fallback encryption', function (): void {
    $key = ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]];
    $compile = fn (array $overrides) => (new ConfigCompiler(logwardConfig('/tmp/logward.log', $overrides)))->compile(['channel' => 'production']);
    $fallback = fn (bool $encrypt): array => ['channels' => ['production' => ['fallback' => ['path' => '/tmp/f.log', 'encrypt' => $encrypt]]]];

    $on = $compile([...$fallback(true), 'security' => $key]);
    $off = $compile([...$fallback(false), 'security' => $key]);

    expect($on->fallbackEncrypt)->toBeTrue()
        ->and($on->fallbackKeys?->currentId())->toBe('k1')
        ->and($off->fallbackEncrypt)->toBeFalse()
        ->and($off->fallbackKeys?->currentId())->toBe('k1')
        ->and($compile([])->fallbackKeys)->toBeNull()
        ->and(fn () => $compile($fallback(true)))
        ->toThrow(ConfigurationException::class, 'channels.production.fallback.encrypt is on but no key is set');
});
