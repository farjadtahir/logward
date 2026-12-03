<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Logward\Channel\LogwardChannelFactory;

/**
 * Configure a "secure" channel that writes an encrypted, hash chained file.
 */
function useSecureLogward(string $path): void
{
    config()->set('logward', logwardConfig($path, [
        'pii' => ['enabled' => false],
        'destinations' => ['local' => ['encrypt' => true, 'hash_chain' => true]],
        'security' => [
            'encryption' => ['key_id' => 'k1', 'key' => testKey('a')],
            'integrity' => ['key_id' => 'i1', 'key' => testKey('b')],
        ],
    ]));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production']);
}

function writeSecureLogs(string $path, int $count): void
{
    useSecureLogward($path);

    for ($i = 0; $i < $count; $i++) {
        Log::channel('secure')->info("Order {$i} paid by jane@example.com");
    }

    app(LogwardChannelFactory::class)->flushAll();
}

it('writes no plain text to an encrypted file', function (): void {
    $path = logwardTempDir().'/secure.log';
    writeSecureLogs($path, 3);

    $contents = (string) file_get_contents($path);

    expect(substr_count($contents, "\n"))->toBe(3)
        ->and($contents)->not->toContain('jane@example.com')
        ->and($contents)->not->toContain('Order');
});

it('decrypts a file back to the original records', function (): void {
    $path = logwardTempDir().'/secure.log';
    writeSecureLogs($path, 2);

    expect(Artisan::call('logward:decrypt', ['path' => $path]))->toBe(0);

    $lines = array_values(array_filter(explode("\n", Artisan::output())));

    expect($lines)->toHaveCount(2)
        ->and(json_decode($lines[1], true)['message'])->toBe('Order 1 paid by jane@example.com');
});

it('decrypts into a new file readable only by the owner', function (): void {
    $dir = logwardTempDir();
    writeSecureLogs($dir.'/secure.log', 1);

    $this->artisan('logward:decrypt', ['path' => $dir.'/secure.log', '--output' => $dir.'/plain.log'])->assertSuccessful();

    expect(file_get_contents($dir.'/plain.log'))->toContain('jane@example.com')
        ->and(fileperms($dir.'/plain.log') & 0777)->toBe(0600);

    $this->artisan('logward:decrypt', ['path' => $dir.'/secure.log', '--output' => $dir.'/plain.log'])->assertFailed();
});

it('verifies the chain and fails after tampering', function (): void {
    $path = logwardTempDir().'/secure.log';
    writeSecureLogs($path, 4);

    $this->artisan('logward:verify', ['paths' => [$path]])
        ->expectsOutputToContain('Chain verified')
        ->assertSuccessful();

    $lines = file($path);
    unset($lines[1]);
    file_put_contents($path, implode('', $lines));

    $this->artisan('logward:verify', ['paths' => [$path]])
        ->expectsOutputToContain('lines missing')
        ->assertFailed();
});

it('prints a usable key', function (): void {
    $this->artisan('logward:key', ['--type' => 'integrity', '--id' => 'i2'])
        ->expectsOutputToContain('LOGWARD_INTEGRITY_KEY=base64:')
        ->expectsOutputToContain('LOGWARD_INTEGRITY_KEY_ID=i2')
        ->assertSuccessful();

    $this->artisan('logward:key', ['--type' => 'wrong'])->assertFailed();
});

it('fails clearly when no key is configured', function (): void {
    config()->set('logward.security.encryption.key', null);

    $this->artisan('logward:decrypt', ['path' => '/tmp/missing.log'])
        ->expectsOutputToContain('LOGWARD_ENCRYPTION_KEY')
        ->assertFailed();
});
