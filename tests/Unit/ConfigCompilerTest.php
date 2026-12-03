<?php

declare(strict_types=1);

use Logward\Config\ConfigCompiler;
use Logward\Exceptions\ConfigurationException;
use Logward\Redaction\RedactionMode;
use Monolog\Level;

it('compiles a valid channel', function (): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log'), 'app-key', '/tmp/fallback.log');

    $settings = $compiler->compile(['driver' => 'logward', 'channel' => 'production', 'level' => 'WARNING']);

    expect($settings->name)->toBe('production')
        ->and($settings->level)->toBe(Level::Warning)
        ->and($settings->profile->name)->toBe('standard')
        ->and($settings->redaction?->mode)->toBe(RedactionMode::Mask)
        ->and($settings->redaction?->keys)->toBe(['password', 'email'])
        ->and(array_keys($settings->destinations))->toBe(['local'])
        ->and($settings->buffer->maxRecords)->toBe(100)
        ->and($settings->fallbackPath)->toBeNull()
        ->and($settings->context)->toBe(['app' => 'testing']);
});

it('lets a channel switch PII off', function (): void {
    $config = logwardConfig('/tmp/logward.log', ['channels' => ['production' => ['pii' => false]]]);

    $settings = (new ConfigCompiler($config))->compile(['channel' => 'production']);

    expect($settings->redaction)->toBeNull();
});

it('falls back to the default fallback path', function (): void {
    $config = logwardConfig('/tmp/logward.log');
    unset($config['channels']['production']['fallback']);

    $settings = (new ConfigCompiler($config, null, '/var/log/fallback.log'))->compile(['channel' => 'production']);

    expect($settings->fallbackPath)->toBe('/var/log/fallback.log');
});

it('rejects invalid configuration with a precise message', function (array $overrides, array $channel, string $message): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', $overrides));

    expect(fn () => $compiler->compile($channel))->toThrow(ConfigurationException::class, $message);
})->with([
    'unknown channel' => [[], ['channel' => 'missing'], 'channel "missing" is not defined'],
    'bad level' => [[], ['channel' => 'production', 'level' => 'loud'], 'channels.production.level'],
    'unknown profile' => [['channels' => ['production' => ['profile' => 'nope']]], ['channel' => 'production'], 'profile "nope"'],
    'unknown destination' => [['channels' => ['production' => ['destinations' => ['cloud']]]], ['channel' => 'production'], 'destination "cloud"'],
    'bad mode' => [['pii' => ['mode' => 'shred']], ['channel' => 'production'], 'pii.mode'],
    'bad pattern' => [['pii' => ['patterns' => ['passport']]], ['channel' => 'production'], 'pii.patterns'],
    'bad regex' => [['pii' => ['custom_patterns' => ['ref' => '/[unclosed/']]], ['channel' => 'production'], 'pii.custom_patterns.ref'],
    'bad batch size' => [['channels' => ['production' => ['transport' => ['batch_size' => 0]]]], ['channel' => 'production'], 'transport.batch_size'],
    'bad key match' => [['pii' => ['key_match' => 'fuzzy']], ['channel' => 'production'], 'pii.key_match'],
]);

it('requires a secret for hash mode', function (): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', ['pii' => ['mode' => 'hash']]));

    expect(fn () => $compiler->compile(['channel' => 'production']))
        ->toThrow(ConfigurationException::class, 'LOGWARD_PII_HASH_KEY');
});

it('uses the app key as the hash secret when none is set', function (): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', ['pii' => ['mode' => 'hash']]), 'base64:abc');

    expect($compiler->compile(['channel' => 'production'])->redaction?->hashKey)->toBe('base64:abc');
});
