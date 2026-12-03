<?php

declare(strict_types=1);

use Logward\Exceptions\EncryptionException;
use Logward\Security\LineEncrypter;

it('encrypts a line into a JSON envelope and back', function (): void {
    $encrypter = new LineEncrypter(testKeyRing());
    $line = '{"message":"card 4111 for jane@example.com"}'."\n";

    $sealed = $encrypter->transform($line);

    expect($sealed)->toEndWith("\n")
        ->not->toContain('jane')
        ->and(LineEncrypter::isEncrypted($sealed))->toBeTrue()
        ->and(json_decode($sealed, true)['_enc']['kid'])->toBe('k1')
        ->and($encrypter->decrypt($sealed))->toBe(rtrim($line));
});

it('uses a fresh IV for every line', function (): void {
    $encrypter = new LineEncrypter(testKeyRing());

    expect($encrypter->transform("{}\n"))->not->toBe($encrypter->transform("{}\n"));
});

it('reads lines written with a rotated out key', function (): void {
    $old = (new LineEncrypter(testKeyRing('k1', 'a')))->transform('{"a":1}'."\n");
    $rotated = new LineEncrypter(testKeyRing('k2', 'b', ['k1' => testKey('a')]));

    expect($rotated->decrypt($old))->toBe('{"a":1}');
});

it('rejects altered or relabelled lines', function (callable $tamper, string $message): void {
    $encrypter = new LineEncrypter(testKeyRing('k2', 'b', ['k1' => testKey('a')]));
    $envelope = json_decode($encrypter->transform('{"amount":100}'."\n"), true);

    expect(fn () => $encrypter->decrypt(json_encode($tamper($envelope))))
        ->toThrow(EncryptionException::class, $message);
})->with([
    'ciphertext edited' => [function (array $e): array {
        $ct = base64_decode($e['_enc']['ct']);
        $ct[0] = chr(ord($ct[0]) ^ 1);
        $e['_enc']['ct'] = base64_encode($ct);

        return $e;
    }, 'authentication failed'],
    'key id swapped' => [function (array $e): array {
        $e['_enc']['kid'] = 'k1';

        return $e;
    }, 'authentication failed'],
    'unknown key' => [function (array $e): array {
        $e['_enc']['kid'] = 'k9';

        return $e;
    }, 'no key with id "k9"'],
    'not an envelope' => [fn (array $e): array => ['message' => 'plain'], 'not a version 1'],
]);
