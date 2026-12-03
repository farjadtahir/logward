<?php

declare(strict_types=1);

use Logward\Redaction\RedactionMode;
use Logward\Redaction\Redactor;

it('redacts values under sensitive keys at any depth', function (): void {
    $redactor = new Redactor(redactionSettings());

    $result = $redactor->redactArray([
        'user' => ['id' => 7, 'Password' => 'hunter2', 'profile' => ['email' => 'a@b.co']],
        'status' => 'ok',
    ]);

    expect($result)->toBe([
        'user' => ['id' => 7, 'Password' => '[REDACTED]', 'profile' => ['email' => '[REDACTED]']],
        'status' => 'ok',
    ]);
});

it('ignores case and separators in key names', function (): void {
    $redactor = new Redactor(redactionSettings(keys: ['credit_card']));

    expect($redactor->isSensitiveKey('creditCard'))->toBeTrue()
        ->and($redactor->isSensitiveKey('Credit-Card'))->toBeTrue()
        ->and($redactor->isSensitiveKey('credit'))->toBeFalse();
});

it('matches partial keys only for key names of five or more characters', function (): void {
    $redactor = new Redactor(redactionSettings(keys: ['password', 'ip']));

    expect($redactor->isSensitiveKey('user_password_hash'))->toBeTrue()
        ->and($redactor->isSensitiveKey('ip'))->toBeTrue()
        ->and($redactor->isSensitiveKey('zip'))->toBeFalse();
});

it('respects exact key matching', function (): void {
    $redactor = new Redactor(redactionSettings(keys: ['password'], partial: false));

    expect($redactor->isSensitiveKey('password'))->toBeTrue()
        ->and($redactor->isSensitiveKey('user_password'))->toBeFalse();
});

it('never redacts allow listed keys', function (): void {
    $redactor = new Redactor(redactionSettings(keys: ['token'], allow: ['csrf_token']));

    expect($redactor->isSensitiveKey('csrf_token'))->toBeFalse()
        ->and($redactor->isSensitiveKey('api_token'))->toBeTrue();
});

it('masks pattern matches inside free text', function (): void {
    $redactor = new Redactor(redactionSettings());

    $text = 'User jane.doe@example.com paid with 4111 1111 1111 1111 from 10.0.0.12, ssn 123-45-6789';

    expect($redactor->redactString($text))
        ->toBe('User [REDACTED] paid with [REDACTED] from [REDACTED], ssn [REDACTED]');
});

it('leaves long numbers that fail the Luhn check alone', function (): void {
    $redactor = new Redactor(redactionSettings(patterns: ['credit_card']));

    expect($redactor->redactString('order 1234567890123456 shipped'))->toBe('order 1234567890123456 shipped');
});

it('masks bearer tokens and JWTs', function (): void {
    $redactor = new Redactor(redactionSettings(patterns: ['bearer_token', 'jwt']));

    expect($redactor->redactString('Authorization: Bearer abcDEF123456.xyz'))->toBe('Authorization: [REDACTED]')
        ->and($redactor->redactString('jwt eyJhbGciOi.eyJzdWIiOi.c2lnbmF0dXJl end'))->toBe('jwt [REDACTED] end');
});

it('produces stable keyed hashes in hash mode', function (): void {
    $redactor = new Redactor(redactionSettings(mode: RedactionMode::Hash));

    $first = $redactor->redactArray(['email' => 'a@b.co']);
    $second = $redactor->redactArray(['email' => 'a@b.co']);

    expect($first['email'])->toStartWith('hash:')
        ->toHaveLength(21)
        ->toBe($second['email'])
        ->not->toContain('a@b.co');
});

it('drops sensitive keys in remove mode but masks text matches', function (): void {
    $redactor = new Redactor(redactionSettings(mode: RedactionMode::Remove));

    expect($redactor->redactArray(['password' => 'x', 'note' => 'mail me at a@b.co']))
        ->toBe(['note' => 'mail me at [REDACTED]']);
});

it('keeps null values under sensitive keys as null', function (): void {
    $redactor = new Redactor(redactionSettings());

    expect($redactor->redactArray(['password' => null]))->toBe(['password' => null]);
});

it('cuts off arrays nested deeper than the limit', function (): void {
    $redactor = new Redactor(redactionSettings(maxDepth: 2));

    expect($redactor->redactArray(['a' => ['b' => ['c' => 'deep']]]))
        ->toBe(['a' => ['b' => '[logward: max depth reached]']]);
});

it('turns objects into something safe to log', function (): void {
    $redactor = new Redactor(redactionSettings());

    $stringable = new class
    {
        public function __toString(): string
        {
            return 'contact a@b.co';
        }
    };

    $json = new class implements JsonSerializable
    {
        public function jsonSerialize(): array
        {
            return ['email' => 'a@b.co', 'id' => 1];
        }
    };

    $broken = new class implements JsonSerializable
    {
        public function jsonSerialize(): never
        {
            throw new RuntimeException('boom');
        }
    };

    $result = $redactor->redactArray([
        'stringable' => $stringable,
        'json' => $json,
        'plain' => new ArrayObject,
        'broken' => $broken,
        'exception' => new RuntimeException('failed for a@b.co'),
    ]);

    expect($result['stringable'])->toBe('contact [REDACTED]')
        ->and($result['json'])->toBe(['email' => '[REDACTED]', 'id' => 1])
        ->and($result['plain'])->toBe('[object ArrayObject]')
        ->and($result['broken'])->toStartWith('[unserializable ')
        ->and($result['exception']['message'])->toBe('failed for [REDACTED]');
});
