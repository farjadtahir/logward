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
    'bad batch size' => [['channels' => ['production' => ['buffer' => ['batch_size' => 0]]]], ['channel' => 'production'], 'buffer.batch_size'],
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

it('compiles destination security only when asked for', function (): void {
    $config = logwardConfig('/tmp/logward.log', [
        'destinations' => ['local' => ['encrypt' => true, 'hash_chain' => true]],
        'security' => [
            'encryption' => ['key_id' => 'k1', 'key' => testKey('a')],
            'integrity' => ['key_id' => 'i1', 'key' => testKey('b')],
        ],
    ]);

    $security = (new ConfigCompiler($config))->compile(['channel' => 'production'])->security['local'];

    expect($security->encryption?->currentId())->toBe('k1')
        ->and($security->integrity?->currentId())->toBe('i1')
        ->and($security->transformers())->toHaveCount(2);

    $plain = (new ConfigCompiler(logwardConfig('/tmp/logward.log')))->compile(['channel' => 'production'])->security['local'];

    expect($plain->transformers())->toBe([]);
});

it('explains how to fix a missing security key', function (string $flag, string $env): void {
    $config = logwardConfig('/tmp/logward.log', ['destinations' => ['local' => [$flag => true]]]);

    expect(fn () => (new ConfigCompiler($config))->compile(['channel' => 'production']))
        ->toThrow(ConfigurationException::class, $env);
})->with([
    ['encrypt', 'LOGWARD_ENCRYPTION_KEY'],
    ['hash_chain', 'LOGWARD_INTEGRITY_KEY'],
]);

it('compiles delivery, queue and volume settings', function (): void {
    $config = logwardConfig('/tmp/logward.log', ['channels' => ['production' => [
        'delivery' => 'queue',
        'queue' => ['connection' => 'redis', 'queue' => 'logs', 'tries' => 3, 'backoff' => '10,60'],
        'sampling' => ['debug' => 0.25, 'INFO' => '1'],
        'rate_limit' => '500',
        'dedupe' => true,
    ]]]);

    $settings = (new ConfigCompiler($config))->compile(['channel' => 'production']);

    expect($settings->delivery)->toBe(Logward\Config\DeliveryMode::Queue)
        ->and($settings->queue?->connection)->toBe('redis')
        ->and($settings->queue?->backoff)->toBe([10, 60])
        ->and($settings->queue?->backoffFor(1))->toBe(10)
        ->and($settings->queue?->backoffFor(9))->toBe(60)
        ->and($settings->gate->sampling)->toBe([Level::Debug->value => 0.25, Level::Info->value => 1.0])
        ->and($settings->gate->rateLimit)->toBe(500)
        ->and($settings->gate->dedupe)->toBeTrue()
        ->and($settings->gate->isActive())->toBeTrue();
});

it('defaults to direct delivery with no volume controls', function (): void {
    $settings = (new ConfigCompiler(logwardConfig('/tmp/logward.log')))->compile(['channel' => 'production']);

    expect($settings->delivery)->toBe(Logward\Config\DeliveryMode::Direct)
        ->and($settings->queue)->toBeNull()
        ->and($settings->gate->isActive())->toBeFalse();
});

it('rejects bad delivery and volume settings', function (array $channel, string $message): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', ['channels' => ['production' => $channel]]));

    expect(fn () => $compiler->compile(['channel' => 'production']))->toThrow(ConfigurationException::class, $message);
})->with([
    'unknown delivery' => [['delivery' => 'carrier-pigeon'], 'channels.production.delivery'],
    'sampling above 1' => [['sampling' => ['debug' => 2]], 'channels.production.sampling.debug'],
    'sampling unknown level' => [['sampling' => ['loud' => 0.5]], 'channels.production.sampling.loud'],
    'negative backoff' => [['delivery' => 'queue', 'queue' => ['backoff' => [-1]]], 'channels.production.queue.backoff'],
]);

it('compiles spool settings with a default path', function (): void {
    $spool = (new ConfigCompiler(logwardConfig('/tmp/logward.log', ['spool' => ['min_free_mb' => 10]])))->spool('/var/spool/logward');

    expect($spool->path)->toBe('/var/spool/logward')
        ->and($spool->minFreeBytes)->toBe(10 * 1024 * 1024)
        ->and($spool->directory('production', '../datadog'))->toBe('/var/spool/logward/production/.._datadog');
});

it('rejects unknown keys and suggests the closest one', function (array $overrides, string $message): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', $overrides));

    expect(fn () => $compiler->compile(['channel' => 'production']))->toThrow(ConfigurationException::class, $message);
})->with([
    'top level' => [['chanels' => []], '"logward" has an unknown key "chanels". Did you mean "channels"?'],
    'channel' => [['channels' => ['production' => ['include_hostname' => true]]], 'Did you mean "include_host"?'],
    'buffer' => [['channels' => ['production' => ['buffer' => ['batch_sise' => 10]]]], 'Did you mean "batch_size"?'],
    'profile' => [['profiles' => ['standard' => ['traces' => true]]], 'Did you mean "trace"?'],
    'pii' => [['pii' => ['pattern' => ['email']]], 'Did you mean "patterns"?'],
    'unrelated name lists the valid keys' => [['channels' => ['production' => ['colour' => 'blue']]], 'Valid keys: level, profile'],
]);

it('rejects unknown keys in built in destinations but not in custom ones', function (): void {
    expect(fn () => Logward\Destinations\LocalFileDestination::fromConfig('local', ['path' => '/tmp/a.log', 'retension_days' => 3]))
        ->toThrow(ConfigurationException::class, 'Did you mean "retention_days"?')
        ->and(fn () => Logward\Destinations\DatadogDestination::fromConfig('datadog', ['api_key' => 'k', 'retry' => ['attempt' => 2]], fakeHttp(new Logward\Tests\Fakes\FakeHttpClient)))
        ->toThrow(ConfigurationException::class, 'destinations.datadog.retry" has an unknown key "attempt". Did you mean "attempts"?');

    $registry = new Logward\Destinations\DestinationRegistry;
    $registry->extend('custom', fn (string $name, array $config) => new Logward\Tests\Fakes\FakeDestination($name));

    expect($registry->make('kafka', ['driver' => 'custom', 'brokers' => 'a,b'])->name())->toBe('kafka');
});

it('compiles the shared rate limit scope', function (): void {
    $config = logwardConfig('/tmp/logward.log', ['channels' => ['production' => ['rate_limit' => 100, 'rate_limit_scope' => 'shared']]]);

    expect((new ConfigCompiler($config))->compile(['channel' => 'production'])->gate->sharedRateLimit)->toBeTrue();

    $bad = logwardConfig('/tmp/logward.log', ['channels' => ['production' => ['rate_limit_scope' => 'global']]]);

    expect(fn () => (new ConfigCompiler($bad))->compile(['channel' => 'production']))
        ->toThrow(ConfigurationException::class, 'channels.production.rate_limit_scope');
});

it('requires an encryption key for an encrypted spool', function (): void {
    $without = new ConfigCompiler(logwardConfig('/tmp/logward.log', ['spool' => ['encrypt' => true]]));

    expect(fn () => $without->spool('/tmp/spool'))->toThrow(ConfigurationException::class, 'spool.encrypt is on but no key is set');

    $with = new ConfigCompiler(logwardConfig('/tmp/logward.log', [
        'spool' => ['encrypt' => true],
        'security' => ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]],
    ]));

    expect($with->spool('/tmp/spool')->encrypt)->toBeTrue()
        ->and($with->spool('/tmp/spool')->encryptionKeys?->currentId())->toBe('k1');
});

it('keeps the key ring available to read old encrypted spool files after encryption is turned off', function (): void {
    $compiler = new ConfigCompiler(logwardConfig('/tmp/logward.log', [
        'security' => ['encryption' => ['key_id' => 'k1', 'key' => testKey('a')]],
    ]));

    $spool = $compiler->spool('/tmp/spool');

    expect($spool->encrypt)->toBeFalse()
        ->and($spool->encryptionKeys)->not->toBeNull();
});

it('compiles the replay schedule', function (): void {
    expect((new ConfigCompiler(logwardConfig('/tmp/logward.log')))->replayEveryMinutes())->toBeNull()
        ->and((new ConfigCompiler(logwardConfig('/tmp/logward.log', ['replay' => ['schedule' => true]])))->replayEveryMinutes())->toBe(5)
        ->and((new ConfigCompiler(logwardConfig('/tmp/logward.log', ['replay' => ['schedule' => true, 'every_minutes' => '15']])))->replayEveryMinutes())->toBe(15)
        ->and(fn () => (new ConfigCompiler(logwardConfig('/tmp/logward.log', ['replay' => ['schedule' => true, 'every_minutes' => 90]])))->replayEveryMinutes())
        ->toThrow(ConfigurationException::class, 'logward.replay.every_minutes');
});

it('compiles request correlation', function (): void {
    $compile = fn (array $correlation, ?string $appKey = 'app-key') => (new ConfigCompiler(
        logwardConfig('/tmp/logward.log', ['correlation' => $correlation]),
        $appKey,
    ))->correlation();

    $defaults = $compile(['enabled' => true]);

    expect($compile([])->enabled)->toBeFalse()
        ->and($defaults->enabled)->toBeTrue()
        ->and($defaults->header)->toBe('X-Request-Id')
        ->and($defaults->user)->toBe('hash')
        ->and($defaults->userHashKey)->toBe('app-key')
        ->and($compile(['enabled' => true, 'user' => false])->user)->toBeNull()
        ->and($compile(['enabled' => true, 'user' => 'id'], null)->userHashKey)->toBeNull()
        ->and(fn () => $compile(['enabled' => true, 'header' => 'X Request Id']))
        ->toThrow(ConfigurationException::class, 'logward.correlation.header')
        ->and(fn () => $compile(['enabled' => true, 'user' => 'email']))
        ->toThrow(ConfigurationException::class, 'logward.correlation.user')
        ->and(fn () => $compile(['enabled' => true], null))
        ->toThrow(ConfigurationException::class, 'APP_KEY')
        ->and(fn () => $compile(['enabled' => true, 'headers' => 'X-Id']))
        ->toThrow(ConfigurationException::class, 'headers');
});
