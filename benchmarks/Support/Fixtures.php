<?php

declare(strict_types=1);

namespace Logward\Benchmarks\Support;

use Logward\Config\ConfigCompiler;
use Logward\Config\RedactionSettings;
use Logward\Redaction\PatternLibrary;
use Logward\Redaction\RedactionMode;
use Logward\Security\KeyRing;

/**
 * Shared inputs, sized like typical application logs.
 */
final class Fixtures
{
    public static function redaction(): RedactionSettings
    {
        $keys = ['password', 'secret', 'token', 'api_key', 'authorization', 'cookie', 'credit_card', 'email', 'phone', 'ip_address'];

        return new RedactionSettings(
            mode: RedactionMode::Mask,
            keys: array_map(ConfigCompiler::normaliseKey(...), $keys),
            allow: [],
            patterns: array_map(PatternLibrary::make(...), ['email', 'credit_card', 'jwt', 'bearer_token']),
            partialKeyMatch: true,
            replacement: '[REDACTED]',
            hashKey: 'benchmark',
            maxDepth: 8,
        );
    }

    /**
     * A context array like a request log: ids, paths, a nested user, one secret.
     *
     * @return array<string, mixed>
     */
    public static function context(int $n = 42): array
    {
        return [
            'request_id' => 'req_'.$n,
            'path' => '/api/orders/'.$n,
            'status' => 200,
            'duration_ms' => 12.5,
            'user' => ['id' => $n, 'email' => "user{$n}@example.com", 'plan' => 'pro'],
            'password' => 'hunter2',
        ];
    }

    public static function line(int $n = 42): string
    {
        return json_encode([
            'timestamp' => '2026-12-04T10:15:30.123+00:00',
            'level' => 'info',
            'channel' => 'production',
            'message' => "Order {$n} created",
            'context' => ['request_id' => 'req_'.$n, 'path' => '/api/orders/'.$n, 'status' => 200],
            'extra' => ['app' => 'shop', 'env' => 'production', 'host' => 'web-1'],
        ], JSON_UNESCAPED_SLASHES)."\n";
    }

    public static function keyRing(string $id, string $seed): KeyRing
    {
        $ring = KeyRing::fromConfig(['key_id' => $id, 'key' => 'base64:'.base64_encode(str_repeat($seed, 32))], 'benchmark');

        assert($ring !== null);

        return $ring;
    }
}
