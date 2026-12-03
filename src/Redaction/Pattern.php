<?php

declare(strict_types=1);

namespace Logward\Redaction;

use Closure;

/**
 * One compiled rule for finding personal data inside free text.
 *
 * The optional hint is a cheap substring that every match must contain.
 * Checking it with str_contains before running the regex skips the PCRE
 * engine for the vast majority of strings, which matters at high volume.
 */
final class Pattern
{
    /**
     * @param  string  $regex  A complete PCRE pattern including delimiters.
     * @param  string|null  $hint  Substring every match contains, or null to always run the regex.
     * @param  Closure(string): bool|null  $validator  Extra check on each match, for example a Luhn test.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $regex,
        public readonly ?string $hint = null,
        public readonly bool $hintIgnoresCase = false,
        public readonly ?Closure $validator = null,
    ) {}

    /**
     * Fast prefilter. False means the regex cannot match, so it can be skipped.
     */
    public function mightMatch(string $value): bool
    {
        if ($this->hint === null) {
            return true;
        }

        return $this->hintIgnoresCase
            ? stripos($value, $this->hint) !== false
            : str_contains($value, $this->hint);
    }

    /**
     * Whether a regex match is a real hit once the validator has looked at it.
     */
    public function accepts(string $match): bool
    {
        return $this->validator === null || ($this->validator)($match);
    }
}
