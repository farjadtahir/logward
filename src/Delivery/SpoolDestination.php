<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;
use Logward\Security\LineEncrypter;
use Logward\Support\Quietly;
use Throwable;

/**
 * Stands in for a network destination in spool mode: each batch is written
 * to its own file in a spool directory, and "logward:ship" sends it later.
 *
 * Each file is written under a temporary name and then renamed, which is
 * atomic, so the shipper never sees half a batch. File names start with a
 * microsecond timestamp, so sorting them by name ships them in order.
 *
 * With spool.encrypt on, every line is encrypted (AES 256 GCM, the same
 * envelope as encrypted log files) and the file gets the ".batch.enc"
 * extension, so spooled logs are never readable on disk. The shipper
 * decrypts them just before sending.
 *
 * Writing a small local file is all a request pays; no network call is
 * made in the request at all.
 */
final class SpoolDestination implements Destination
{
    public const EXTENSION = '.batch';

    public const ENCRYPTED_EXTENSION = '.batch.enc';

    public function __construct(
        private readonly string $name,
        private readonly string $directory,
        private readonly int $minFreeBytes,
        private readonly ?LineEncrypter $encrypter = null,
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

        self::writeBatch($this->directory, self::newFileName($this->encrypter !== null), $lines, $this->name, $this->encrypter);
    }

    public function close(): void {}

    /**
     * A name that sorts by creation time and cannot clash between processes.
     */
    public static function newFileName(bool $encrypted = false): string
    {
        return sprintf(
            '%017d-%07d-%s%s',
            (int) (microtime(true) * 1_000_000),
            getmypid() ?: 0,
            bin2hex(random_bytes(4)),
            $encrypted ? self::ENCRYPTED_EXTENSION : self::EXTENSION,
        );
    }

    /**
     * When a batch file was written, in Unix time, read from its name.
     */
    public static function writtenAt(string $file): ?float
    {
        $stamp = substr(basename($file), 0, 17);

        return ctype_digit($stamp) ? (int) $stamp / 1_000_000 : null;
    }

    /**
     * The same file name with the extension that matches $encrypted, so a
     * rewritten batch keeps its place in the order.
     */
    public static function renamedFor(string $fileName, bool $encrypted): string
    {
        $stem = self::isEncryptedFile($fileName)
            ? substr($fileName, 0, -strlen(self::ENCRYPTED_EXTENSION))
            : substr($fileName, 0, -strlen(self::EXTENSION));

        return $stem.($encrypted ? self::ENCRYPTED_EXTENSION : self::EXTENSION);
    }

    public static function isEncryptedFile(string $path): bool
    {
        return str_ends_with($path, self::ENCRYPTED_EXTENSION);
    }

    /**
     * Write lines to $directory/$fileName atomically, replacing any file of
     * that name, encrypting each line first when an encrypter is given.
     *
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    public static function writeBatch(string $directory, string $fileName, array $lines, string $destination, ?LineEncrypter $encrypter = null): void
    {
        if ($encrypter !== null) {
            try {
                $lines = array_map($encrypter->transform(...), $lines);
            } catch (Throwable $error) {
                // Never fall back to writing plain text.
                throw DestinationException::deliveryFailed($destination, 'could not encrypt a spool batch: '.$error->getMessage(), previous: $error);
            }
        }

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
