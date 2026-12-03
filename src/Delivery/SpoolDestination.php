<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;
use Logward\Support\Quietly;

/**
 * Stands in for a network destination in spool mode: each batch is written
 * to its own file in a spool directory, and "logward:ship" sends it later.
 *
 * Each file is written under a temporary name and then renamed, which is
 * atomic, so the shipper never sees half a batch. File names start with a
 * microsecond timestamp, so sorting them by name ships them in order.
 *
 * Writing a small local file is all a request pays; no network call is
 * made in the request at all.
 */
final class SpoolDestination implements Destination
{
    public const EXTENSION = '.batch';

    public function __construct(
        private readonly string $name,
        private readonly string $directory,
        private readonly int $minFreeBytes,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        if ($lines === []) {
            return;
        }

        self::ensureDirectory($this->directory, $this->name);

        $free = Quietly::run(fn (): float|false => disk_free_space($this->directory))[0];

        if ($free !== false && $free < $this->minFreeBytes) {
            throw DestinationException::deliveryFailed($this->name, sprintf(
                'spool disk has %d MB free, below the %d MB minimum',
                (int) ($free / 1048576),
                (int) ($this->minFreeBytes / 1048576),
            ));
        }

        self::writeBatch($this->directory, self::newFileName(), $lines, $this->name);
    }

    public function close(): void {}

    /**
     * A name that sorts by creation time and cannot clash between processes.
     */
    public static function newFileName(): string
    {
        return sprintf('%017d-%07d-%s%s', (int) (microtime(true) * 1_000_000), getmypid() ?: 0, bin2hex(random_bytes(4)), self::EXTENSION);
    }

    /**
     * Write lines to $directory/$fileName atomically, replacing any file of that name.
     *
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    public static function writeBatch(string $directory, string $fileName, array $lines, string $destination): void
    {
        $target = $directory.DIRECTORY_SEPARATOR.$fileName;
        $temporary = $target.'.'.bin2hex(random_bytes(4)).'.tmp';

        [$written, $warning] = Quietly::run(static fn (): int|false => file_put_contents($temporary, implode('', $lines)));

        if ($written === false) {
            throw DestinationException::deliveryFailed($destination, "could not write spool file {$temporary}: ".($warning ?? 'unknown error'));
        }

        [$renamed, $warning] = Quietly::run(static fn (): bool => rename($temporary, $target));

        if (! $renamed) {
            Quietly::run(static fn (): bool => unlink($temporary));

            throw DestinationException::deliveryFailed($destination, 'could not move spool file into place: '.($warning ?? 'unknown error'));
        }
    }

    /**
     * @throws DestinationException
     */
    public static function ensureDirectory(string $directory, string $destination): void
    {
        if (is_dir($directory)) {
            return;
        }

        // Spooled logs can hold personal data, so only the owner and group may read them.
        [$created, $warning] = Quietly::run(static fn (): bool => mkdir($directory, 0750, true));

        if (! $created && ! is_dir($directory)) {
            throw DestinationException::deliveryFailed($destination, "could not create spool directory {$directory}: ".($warning ?? 'unknown error'));
        }
    }
}
