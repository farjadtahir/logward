<?php

declare(strict_types=1);

use Logward\Exceptions\ConfigurationException;
use Logward\Security\KeyRing;

it('returns null when no key is configured', function (): void {
    expect(KeyRing::fromConfig(['key' => null], 'x'))->toBeNull()
        ->and(KeyRing::fromConfig(['key' => ''], 'x'))->toBeNull();
});

it('decodes base64 and hex keys', function (): void {
    $base64 = KeyRing::fromConfig(['key_id' => 'k1', 'key' => testKey('a')], 'x');
    $hex = KeyRing::fromConfig(['key_id' => 'k1', 'key' => 'hex:'.bin2hex(str_repeat('a', 32))], 'x');

    expect($base64?->current())->toBe(str_repeat('a', 32))
        ->and($hex?->current())->toBe(str_repeat('a', 32));
});

it('reads previous keys from an array or an env style string', function (): void {
    $fromArray = testKeyRing('k2', 'b', ['k1' => testKey('a')]);
    $fromString = KeyRing::fromConfig([
        'key_id' => 'k3',
        'key' => testKey('c'),
        'previous_keys' => 'k2:'.testKey('b').', k1:'.testKey('a'),
    ], 'x');

    expect($fromArray->ids())->toBe(['k2', 'k1'])
        ->and($fromArray->get('k1'))->toBe(str_repeat('a', 32))
        ->and($fromString?->ids())->toBe(['k3', 'k2', 'k1'])
        ->and($fromString?->get('missing'))->toBeNull();
});

it('rejects bad keys without echoing them', function (array $config, string $message): void {
    try {
        KeyRing::fromConfig($config, 'security.encryption');
        $this->fail('Expected a ConfigurationException.');
    } catch (ConfigurationException $error) {
        expect($error->getMessage())->toContain($message)
            ->not->toContain('c2VjcmV0');
    }
})->with([
    'no prefix' => [['key' => 'c2VjcmV0'], 'must start with "base64:"'],
    'too short' => [['key' => 'base64:c2VjcmV0'], 'exactly 32 bytes'],
    'bad id' => [['key_id' => 'has space', 'key' => testKey('a')], 'security.encryption.key_id'],
    'duplicate id' => [['key_id' => 'k1', 'key' => testKey('a'), 'previous_keys' => ['k1' => testKey('b')]], 'used twice'],
    'bad previous string' => [['key' => testKey('a'), 'previous_keys' => 'c2VjcmV0'], 'previous_keys entries'],
]);

it('keeps key bytes out of debug output', function (): void {
    $dump = print_r(testKeyRing(), true);

    expect($dump)->not->toContain(str_repeat('a', 32))
        ->toContain('k1');
});

it('generates keys the ring accepts', function (): void {
    expect(KeyRing::fromConfig(['key' => KeyRing::generate()], 'x'))->toBeInstanceOf(KeyRing::class);
});
