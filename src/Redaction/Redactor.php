<?php

declare(strict_types=1);

namespace Logward\Redaction;

use BackedEnum;
use DateTimeInterface;
use JsonSerializable;
use Logward\Config\ConfigCompiler;
use Logward\Config\RedactionSettings;
use Logward\Support\ThrowableNormalizer;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Removes personal data from log messages, context and extra fields.
 *
 * Two independent checks run:
 *  1. Key checks: a value stored under a sensitive key (password, email,
 *     token...) is replaced whatever it contains.
 *  2. Pattern checks: free text is scanned for things like emails and card
 *     numbers, wherever they appear.
 *
 * The class is framework independent and holds no per record state apart
 * from a bounded cache of key decisions, so one instance can serve a long
 * running worker safely.
 */
final class Redactor
{
    /** Upper bound on cached key decisions, so unusual key sets cannot grow memory forever. */
    private const KEY_CACHE_LIMIT = 2048;

    /** Characters kept from the HMAC in hash mode: 64 bits is plenty to correlate, short enough to read. */
    private const HASH_LENGTH = 16;

    private const DEPTH_MARKER = '[logward: max depth reached]';

    /** @var array<string, true> */
    private readonly array $keySet;

    /** @var array<string, true> */
    private readonly array $allowSet;

    /** One alternation regex for partial key matching, compiled once. */
    private readonly ?string $partialKeyRegex;

    /** @var array<string, bool> Raw key to "is sensitive" decision. */
    private array $keyDecisions = [];

    public function __construct(private readonly RedactionSettings $settings)
    {
        $this->keySet = array_fill_keys($settings->keys, true);
        $this->allowSet = array_fill_keys($settings->allow, true);
        $this->partialKeyRegex = $this->buildPartialKeyRegex();
    }

    /**
     * Mask every pattern match inside a piece of free text.
     */
    public function redactString(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        foreach ($this->settings->patterns as $pattern) {
            if (! $pattern->mightMatch($value)) {
                continue;
            }

            $result = preg_replace_callback(
                $pattern->regex,
                fn (array $match): string => $pattern->accepts($match[0]) ? $this->replacementFor($match[0]) : $match[0],
                $value,
            );

            // A PCRE failure (backtrack limit, invalid UTF-8) means we cannot
            // tell whether the text holds personal data. Fail closed: hide it all.
            if ($result === null) {
                return $this->replacementFor($value);
            }

            $value = $result;
        }

        return $value;
    }

    /**
     * Redact an array such as a record's context or extra.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redactArray(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                if ($this->settings->mode === RedactionMode::Remove) {
                    unset($data[$key]);

                    continue;
                }

                $data[$key] = $value === null ? null : $this->replacementFor($value);

                continue;
            }

            $data[$key] = $this->redactValue($value, $depth + 1);
        }

        return $data;
    }

    /**
     * Redact any value that can appear in a log record.
     */
    public function redactValue(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return $this->redactString($value);
        }

        if (is_array($value)) {
            return $depth >= $this->settings->maxDepth ? self::DEPTH_MARKER : $this->redactArray($value, $depth);
        }

        if (is_object($value)) {
            return $this->redactObject($value, $depth);
        }

        // int, float, bool, null and resources carry no free text to scan.
        return $value;
    }

    /**
     * Whether a key name marks its value as sensitive. Decisions are cached
     * because the same few dozen keys repeat on almost every record.
     */
    public function isSensitiveKey(string $key): bool
    {
        if (isset($this->keyDecisions[$key])) {
            return $this->keyDecisions[$key];
        }

        if (count($this->keyDecisions) >= self::KEY_CACHE_LIMIT) {
            $this->keyDecisions = [];
        }

        $normalised = ConfigCompiler::normaliseKey($key);

        $sensitive = ! isset($this->allowSet[$normalised])
            && (isset($this->keySet[$normalised])
                || ($this->partialKeyRegex !== null && preg_match($this->partialKeyRegex, $normalised) === 1));

        return $this->keyDecisions[$key] = $sensitive;
    }

    /**
     * Objects are turned into something inspectable before redaction. Anything
     * that cannot be inspected is replaced by its class name rather than
     * passed on, because a formatter would otherwise dump its public
     * properties without any redaction.
     */
    private function redactObject(object $value, int $depth): mixed
    {
        try {
            return match (true) {
                $value instanceof DateTimeInterface => $value,
                $value instanceof Throwable => $this->redactValue(ThrowableNormalizer::normalize($value, false, 0), $depth),
                $value instanceof BackedEnum => $value->value,
                $value instanceof UnitEnum => $value->name,
                $value instanceof JsonSerializable => $this->redactValue($value->jsonSerialize(), $depth),
                $value instanceof Stringable => $this->redactString((string) $value),
                default => '[object '.$value::class.']',
            };
        } catch (Throwable) {
            // User code (jsonSerialize, __toString) failed. Never let that escape.
            return '[unserializable '.$value::class.']';
        }
    }

    private function replacementFor(mixed $value): string
    {
        if ($this->settings->mode !== RedactionMode::Hash) {
            return $this->settings->replacement;
        }

        $hash = hash_hmac('sha256', $this->stringify($value), $this->settings->hashKey);

        return 'hash:'.substr($hash, 0, self::HASH_LENGTH);
    }

    private function stringify(mixed $value): string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }

        $json = json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? get_debug_type($value) : $json;
    }

    private function buildPartialKeyRegex(): ?string
    {
        if (! $this->settings->partialKeyMatch) {
            return null;
        }

        $candidates = array_filter(
            $this->settings->keys,
            static fn (string $key): bool => strlen($key) >= ConfigCompiler::minPartialKeyLength(),
        );

        if ($candidates === []) {
            return null;
        }

        // Keys are already lowercase letters and digits, so no escaping is needed.
        return '/'.implode('|', $candidates).'/';
    }
}
