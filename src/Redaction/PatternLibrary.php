<?php

declare(strict_types=1);

namespace Logward\Redaction;

use InvalidArgumentException;

/**
 * Built in patterns that can be switched on by name in config/logward.php.
 *
 * Each pattern is tuned to be cheap: a substring hint where one exists and
 * bounded quantifiers so a hostile string cannot trigger runaway
 * backtracking. Patterns that produce many false positives (phone numbers,
 * names, street addresses) are deliberately left out; add them as custom
 * patterns when your data needs them.
 */
final class PatternLibrary
{
    /**
     * Names of every built in pattern.
     *
     * @return list<string>
     */
    public static function names(): array
    {
        return ['email', 'credit_card', 'ipv4', 'jwt', 'bearer_token', 'us_ssn'];
    }

    public static function has(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    /**
     * Build a built in pattern by name. Callers check has() first.
     */
    public static function make(string $name): Pattern
    {
        return match ($name) {
            'email' => new Pattern(
                'email',
                '/[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9\-]{1,63}(?:\.[A-Za-z0-9\-]{1,63}){0,8}\.[A-Za-z]{2,24}/',
                '@',
            ),
            'credit_card' => new Pattern(
                'credit_card',
                '/(?<![\d])\d(?:[ \-]?\d){12,18}(?![\d])/',
                null,
                false,
                static fn (string $match): bool => self::passesLuhn($match),
            ),
            'ipv4' => new Pattern(
                'ipv4',
                '/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?![\d.])/',
                '.',
            ),
            'jwt' => new Pattern(
                'jwt',
                '/eyJ[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}\.[A-Za-z0-9_\-]{5,}/',
                'eyJ',
            ),
            'bearer_token' => new Pattern(
                'bearer_token',
                '/\bbearer\s+[A-Za-z0-9\-._~+\/]{8,}=*/i',
                'bearer',
                true,
            ),
            'us_ssn' => new Pattern(
                'us_ssn',
                '/(?<![\d\-])\d{3}-\d{2}-\d{4}(?![\d\-])/',
                '-',
            ),
            default => throw new InvalidArgumentException(sprintf('Unknown built in pattern "%s".', $name)),
        };
    }

    /**
     * Luhn checksum, used to keep order numbers and timestamps that happen
     * to be 13 to 19 digits long from being masked as card numbers.
     */
    public static function passesLuhn(string $candidate): bool
    {
        $digits = preg_replace('/\D/', '', $candidate) ?? '';
        $length = strlen($digits);

        if ($length < 13 || $length > 19) {
            return false;
        }

        $sum = 0;
        $double = false;

        for ($i = $length - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
