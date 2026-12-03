<?php

declare(strict_types=1);

namespace Logward\Security;

use Logward\Exceptions\ConfigurationException;
use SensitiveParameter;

/**
 * A current key for writing plus older keys that are still accepted for reading.
 *
 * Rotation works by making a new key current and moving the old one to the
 * previous keys. New lines use the new key, and every line records the id
 * of the key it used, so older lines stay readable for as long as their
 * key is kept.
 *
 * Keys are 32 random bytes, written in config as "base64:..." or "hex:...".
 * They never appear in exception messages, var_dump or print_r output.
 */
final class KeyRing
{
    public const KEY_BYTES = 32;

    private const KEY_ID_PATTERN = '/^[A-Za-z0-9_.\-]{1,32}$/';

    /**
     * @param  array<string, string>  $keys  Key id to raw key bytes, including the current key.
     */
    private function __construct(
        private readonly string $currentId,
        #[SensitiveParameter] private readonly array $keys,
    ) {}

    /**
     * Build a ring from a config section with key_id, key and previous_keys.
     *
     * Returns null when no key is set, so callers can decide whether that is
     * an error (it is when a destination asks for encryption).
     *
     * previous_keys accepts an array of id => key, or a string such as
     * "k0:base64:AAA...,old:hex:BBB..." because environment variables are strings.
     *
     * @param  array<mixed>  $config
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(#[SensitiveParameter] array $config, string $path): ?self
    {
        $key = $config['key'] ?? null;

        if ($key === null || $key === '') {
            return null;
        }

        $currentId = $config['key_id'] ?? 'k1';

        if (! is_string($currentId) || preg_match(self::KEY_ID_PATTERN, $currentId) !== 1) {
            throw ConfigurationException::invalidValue("{$path}.key_id", 'letters, digits, dot, dash or underscore (1 to 32 characters)', $currentId);
        }

        $keys = [$currentId => self::decodeKey($key, "{$path}.key")];

        foreach (self::previousKeys($config['previous_keys'] ?? null, "{$path}.previous_keys") as $id => $encoded) {
            if (isset($keys[$id])) {
                throw new ConfigurationException(sprintf('Logward key id "%s" is used twice in %s.', $id, $path));
            }

            $keys[$id] = self::decodeKey($encoded, "{$path}.previous_keys.{$id}");
        }

        return new self($currentId, $keys);
    }

    /**
     * A new random key in the "base64:..." form config expects.
     */
    public static function generate(): string
    {
        return 'base64:'.base64_encode(random_bytes(self::KEY_BYTES));
    }

    public function currentId(): string
    {
        return $this->currentId;
    }

    public function current(): string
    {
        return $this->keys[$this->currentId];
    }

    /**
     * The key with this id, or null if it is not in the ring.
     */
    public function get(string $id): ?string
    {
        return $this->keys[$id] ?? null;
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return array_keys($this->keys);
    }

    /**
     * Keep key bytes out of debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['currentId' => $this->currentId, 'ids' => $this->ids()];
    }

    /**
     * @return array<string, mixed>
     */
    private static function previousKeys(mixed $value, string $path): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_array($value)) {
            foreach (array_keys($value) as $id) {
                if (! is_string($id) || preg_match(self::KEY_ID_PATTERN, $id) !== 1) {
                    throw ConfigurationException::invalidValue($path, 'an array of key id => key', $id);
                }
            }

            /** @var array<string, mixed> $value */
            return $value;
        }

        if (! is_string($value)) {
            throw ConfigurationException::invalidValue($path, 'an array or a string like "id:base64:..."', $value);
        }

        $keys = [];

        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            $separator = strpos($entry, ':');

            if ($entry === '' || $separator === false) {
                throw new ConfigurationException(sprintf('Logward %s entries must look like "id:base64:...".', $path));
            }

            $id = substr($entry, 0, $separator);

            if (preg_match(self::KEY_ID_PATTERN, $id) !== 1) {
                throw new ConfigurationException(sprintf('Logward %s has an invalid key id.', $path));
            }

            $keys[$id] = substr($entry, $separator + 1);
        }

        return $keys;
    }

    private static function decodeKey(#[SensitiveParameter] mixed $value, string $path): string
    {
        // The value itself is never put in the message, only its problem.
        if (! is_string($value)) {
            throw new ConfigurationException(sprintf('Logward %s must be a string such as "base64:...".', $path));
        }

        $decoded = match (true) {
            str_starts_with($value, 'base64:') => base64_decode(substr($value, 7), true),
            str_starts_with($value, 'hex:') => ctype_xdigit(substr($value, 4)) ? hex2bin(substr($value, 4)) : false,
            default => throw new ConfigurationException(sprintf(
                'Logward %s must start with "base64:" or "hex:". Run "php artisan logward:key" to create one.',
                $path,
            )),
        };

        if ($decoded === false || strlen($decoded) !== self::KEY_BYTES) {
            throw new ConfigurationException(sprintf(
                'Logward %s must decode to exactly %d bytes. Run "php artisan logward:key" to create one.',
                $path,
                self::KEY_BYTES,
            ));
        }

        return $decoded;
    }
}
