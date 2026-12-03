<?php

declare(strict_types=1);

namespace Logward\Exceptions;

/**
 * Raised while a channel is being built from invalid configuration.
 *
 * This is the only Logward error that is allowed to escape, and only at
 * channel creation time. Laravel's log manager catches it there and falls
 * back to its emergency logger, so a broken config is surfaced loudly in
 * the emergency log without taking the application down.
 */
final class ConfigurationException extends LogwardException
{
    /**
     * Build an error for a value that has the wrong type or shape.
     *
     * @param  string  $path  Dotted config path, for example "channels.production.level".
     * @param  string  $expected  Short description of what was expected.
     */
    public static function invalidValue(string $path, string $expected, mixed $given): self
    {
        return new self(sprintf(
            'Logward config "%s" must be %s, %s given.',
            $path,
            $expected,
            get_debug_type($given),
        ));
    }

    /**
     * A key that this section does not have, usually a typo. The closest
     * valid key is suggested when there is one.
     *
     * @param  list<string>  $known
     */
    public static function unknownKey(string $path, string $key, array $known): self
    {
        $suggestion = null;
        $best = PHP_INT_MAX;

        foreach ($known as $candidate) {
            $distance = levenshtein(strtolower($key), $candidate);

            if ($distance < $best) {
                $best = $distance;
                $suggestion = $candidate;
            }
        }

        $hint = $suggestion !== null && $best <= max(2, intdiv(strlen($key), 3))
            ? sprintf(' Did you mean "%s"?', $suggestion)
            : sprintf(' Valid keys: %s.', implode(', ', $known));

        return new self(sprintf('Logward config "%s" has an unknown key "%s".%s', $path, $key, $hint));
    }

    public static function unknownChannel(string $channel): self
    {
        return new self(sprintf(
            'Logward channel "%s" is not defined in config/logward.php under "channels".',
            $channel,
        ));
    }

    public static function unknownProfile(string $profile, string $channel): self
    {
        return new self(sprintf(
            'Logward channel "%s" uses profile "%s", which is not defined under "profiles".',
            $channel,
            $profile,
        ));
    }

    public static function unknownDestination(string $destination, string $channel): self
    {
        return new self(sprintf(
            'Logward channel "%s" sends to destination "%s", which is not defined under "destinations".',
            $channel,
            $destination,
        ));
    }

    public static function unknownDriver(string $driver, string $destination): self
    {
        return new self(sprintf(
            'Logward destination "%s" uses driver "%s", which is not registered.',
            $destination,
            $driver,
        ));
    }
}
