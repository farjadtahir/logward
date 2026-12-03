<?php

declare(strict_types=1);

namespace Logward\Config;

use Logward\Redaction\Pattern;
use Logward\Redaction\RedactionMode;

/**
 * Compiled PII settings for one channel. Only built when PII is enabled,
 * so a channel with PII off carries no redaction cost at all.
 */
final class RedactionSettings
{
    /**
     * @param  list<string>  $keys  Normalised sensitive key names (lowercase, letters and digits only).
     * @param  list<string>  $allow  Normalised key names that are never redacted.
     * @param  list<Pattern>  $patterns  Patterns applied to free text, in order.
     * @param  bool  $partialKeyMatch  Also redact keys that contain a sensitive key name.
     * @param  string  $hashKey  Secret used for keyed hashing in hash mode.
     * @param  int  $maxDepth  How deep nested arrays are walked before being cut off.
     */
    public function __construct(
        public readonly RedactionMode $mode,
        public readonly array $keys,
        public readonly array $allow,
        public readonly array $patterns,
        public readonly bool $partialKeyMatch,
        public readonly string $replacement,
        public readonly string $hashKey,
        public readonly int $maxDepth,
    ) {}
}
