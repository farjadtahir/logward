<?php

declare(strict_types=1);

use Logward\Config\ConfigCompiler;
use Logward\Config\RedactionSettings;
use Logward\Redaction\PatternLibrary;
use Logward\Redaction\RedactionMode;
use Logward\Tests\TestCase;

uses(TestCase::class)->in('Feature');

/**
 * A fresh, empty directory for one test. Cleaned up at shutdown.
 */
function logwardTempDir(): string
{
    $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'logward_'.bin2hex(random_bytes(6));
    mkdir($dir, 0775, true);

    register_shutdown_function(static function () use ($dir): void {
        if (! is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    });

    return $dir;
}

/**
 * Redaction settings with sensible test defaults.
 *
 * @param  list<string>  $patterns
 * @param  list<string>  $keys
 * @param  list<string>  $allow
 */
function redactionSettings(
    RedactionMode $mode = RedactionMode::Mask,
    array $keys = ['password', 'email', 'token', 'ip'],
    array $patterns = ['email', 'credit_card', 'jwt', 'bearer_token', 'ipv4', 'us_ssn'],
    array $allow = [],
    bool $partial = true,
    int $maxDepth = 8,
): RedactionSettings {
    return new RedactionSettings(
        mode: $mode,
        keys: array_map(ConfigCompiler::normaliseKey(...), $keys),
        allow: array_map(ConfigCompiler::normaliseKey(...), $allow),
        patterns: array_map(PatternLibrary::make(...), $patterns),
        partialKeyMatch: $partial,
        replacement: '[REDACTED]',
        hashKey: 'test-secret',
        maxDepth: $maxDepth,
    );
}

/**
 * A minimal valid config/logward.php array, with overrides merged in.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function logwardConfig(string $logPath, array $overrides = []): array
{
    return array_replace_recursive([
        'profiles' => [
            'standard' => ['context' => true, 'extra' => true, 'trace' => false, 'max_message_length' => 0],
            'minimal' => ['context' => false, 'extra' => false, 'trace' => false, 'max_message_length' => 20],
        ],
        'pii' => [
            'enabled' => true,
            'mode' => 'mask',
            'keys' => ['password', 'email'],
            'patterns' => ['email'],
        ],
        'destinations' => [
            'local' => ['driver' => 'file', 'path' => $logPath, 'rotation' => 'none'],
        ],
        'channels' => [
            'production' => [
                'profile' => 'standard',
                'destinations' => ['local'],
                'transport' => ['batch_size' => 100, 'flush_interval' => 0],
                'fallback' => false,
                'context' => ['app' => 'testing'],
                'include_host' => false,
            ],
        ],
    ], $overrides);
}

/**
 * A key ring with deterministic test keys.
 *
 * @param  array<string, string>  $previous  Key id => key string, for rotation tests.
 */
function testKeyRing(string $id = 'k1', string $seed = 'a', array $previous = []): Logward\Security\KeyRing
{
    $ring = Logward\Security\KeyRing::fromConfig([
        'key_id' => $id,
        'key' => 'base64:'.base64_encode(str_repeat($seed, 32)),
        'previous_keys' => $previous,
    ], 'test');

    assert($ring !== null);

    return $ring;
}

function testKey(string $seed): string
{
    return 'base64:'.base64_encode(str_repeat($seed, 32));
}

/**
 * HTTP dependencies wired to a fake client, an in memory state store and
 * no real sleeping.
 *
 * @param  list<string>  $allowedHosts
 * @param  array<string, string>  $env
 */
function fakeHttp(
    Logward\Tests\Fakes\FakeHttpClient $client,
    ?Logward\Contracts\StateStore $state = null,
    array $allowedHosts = [],
    array $env = [],
): Logward\Transport\HttpDependencies {
    return new Logward\Transport\HttpDependencies(
        $state ?? new Logward\State\MemoryStore,
        Logward\Transport\HostPolicy::allowing($allowedHosts),
        static fn (): Logward\Contracts\HttpClient => $client,
        static function (int $milliseconds): void {},
        static fn (string $name): ?string => $env[$name] ?? null,
    );
}

/**
 * A formatted record line like the JSON Lines formatter produces.
 */
function jsonLine(int $n, string $message = 'event'): string
{
    return json_encode(['timestamp' => '2026-12-04T10:00:00.000+00:00', 'level' => 'info', 'channel' => 'test', 'message' => "{$message} {$n}"])."\n";
}
