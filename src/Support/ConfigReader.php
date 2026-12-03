<?php

declare(strict_types=1);

namespace Logward\Support;

use Logward\Exceptions\ConfigurationException;

/**
 * Typed, validated access to one section of config, for destination factories.
 *
 * Every error names the full config path, for example
 * "destinations.datadog.timeout", so a mistake is easy to find. Numeric
 * strings are accepted where numbers are expected, because values from
 * env() are always strings.
 */
final class ConfigReader
{
    /**
     * @param  array<mixed>  $config
     */
    public function __construct(
        private readonly array $config,
        private readonly string $prefix,
    ) {}

    public function path(string $key): string
    {
        return $this->prefix.'.'.$key;
    }

    /**
     * A required non empty string, or the default when one is given.
     */
    public function string(string $key, ?string $default = null): string
    {
        $value = $this->config[$key] ?? $default;

        if (! is_string($value) || $value === '') {
            throw ConfigurationException::invalidValue($this->path($key), 'a non empty string', $value);
        }

        return $value;
    }

    public function nullableString(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value)) {
            throw ConfigurationException::invalidValue($this->path($key), 'a string or null', $value);
        }

        return $value;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->config[$key] ?? $default;

        if (! is_bool($value)) {
            throw ConfigurationException::invalidValue($this->path($key), 'true or false', $value);
        }

        return $value;
    }

    public function int(string $key, int $default, int $min, ?int $max = null): int
    {
        $value = $this->config[$key] ?? $default;

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $min || ($max !== null && $value > $max)) {
            $range = $max === null ? "at least {$min}" : "from {$min} to {$max}";

            throw ConfigurationException::invalidValue($this->path($key), "an integer {$range}", $value);
        }

        return $value;
    }

    public function float(string $key, float $default, float $min): float
    {
        $value = $this->config[$key] ?? $default;

        if (is_string($value) && is_numeric($value)) {
            $value = (float) $value;
        }

        if ((! is_int($value) && ! is_float($value)) || $value < $min) {
            throw ConfigurationException::invalidValue($this->path($key), "a number of at least {$min}", $value);
        }

        return (float) $value;
    }

    /**
     * A nested section; missing means empty.
     */
    public function section(string $key): self
    {
        $value = $this->config[$key] ?? [];

        if (! is_array($value)) {
            throw ConfigurationException::invalidValue($this->path($key), 'an array', $value);
        }

        return new self($value, $this->path($key));
    }

    /**
     * Reject keys this section does not define, so a typo fails loudly at
     * startup instead of silently falling back to a default.
     *
     * @param  list<string>  $known
     *
     * @throws ConfigurationException
     */
    public function onlyKeys(array $known): void
    {
        foreach (array_keys($this->config) as $key) {
            if (! in_array($key, $known, true)) {
                throw ConfigurationException::unknownKey($this->prefix, (string) $key, $known);
            }
        }
    }

    /**
     * The raw section, for keys that are names rather than fixed options.
     *
     * @return array<mixed>
     */
    public function toArray(): array
    {
        return $this->config;
    }

    /**
     * A list of strings, given as an array or a comma separated string.
     *
     * @return list<string>
     */
    public function stringList(string $key): array
    {
        $value = $this->config[$key] ?? [];

        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            throw ConfigurationException::invalidValue($this->path($key), 'a list or a comma separated string', $value);
        }

        $list = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw ConfigurationException::invalidValue($this->path($key), 'a list of strings', $item);
            }

            if (trim($item) !== '') {
                $list[] = trim($item);
            }
        }

        return $list;
    }

    /**
     * A map of string keys to string values, such as HTTP headers.
     *
     * @return array<string, string>
     */
    public function stringMap(string $key): array
    {
        $value = $this->config[$key] ?? [];

        if (! is_array($value)) {
            throw ConfigurationException::invalidValue($this->path($key), 'an array of name => value', $value);
        }

        $map = [];

        foreach ($value as $name => $item) {
            if (! is_string($name) || ! is_string($item)) {
                throw ConfigurationException::invalidValue($this->path($key), 'an array of string name => string value', $item);
            }

            $map[$name] = $item;
        }

        return $map;
    }
}
