<?php

declare(strict_types=1);

use Logward\Redaction\PatternLibrary;

it('builds every advertised pattern with a valid regex', function (string $name): void {
    $pattern = PatternLibrary::make($name);

    expect($pattern->name)->toBe($name)
        ->and(preg_match($pattern->regex, ''))->not->toBeFalse();
})->with(PatternLibrary::names());

it('validates card numbers with the Luhn checksum', function (string $number, bool $valid): void {
    expect(PatternLibrary::passesLuhn($number))->toBe($valid);
})->with([
    ['4111111111111111', true],
    ['4111 1111 1111 1111', true],
    ['5500-0000-0000-0004', true],
    ['4111111111111112', false],
    ['123456789012', false],
]);

it('skips the regex when the hint is absent', function (): void {
    $email = PatternLibrary::make('email');

    expect($email->mightMatch('no at sign here'))->toBeFalse()
        ->and($email->mightMatch('a@b.co'))->toBeTrue();
});
