<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;
use Logward\Exceptions\LogwardException;
use Logward\Security\LineEncrypter;
use Logward\Support\Quietly;
use Throwable;

/**
 * Sends spooled batches for one destination, oldest first.
 *
 * Guarantees:
 *  - A batch file is deleted only after its lines were delivered, so a
 *    crash at any point can only cause a resend, never a loss.
 *  - After a partial failure only the undelivered lines are kept.
 *  - Lines the service refused (isRejected) are moved to a "failed" folder
 *    instead of blocking everything behind them. Everything else, bad
 *    credentials included, stays in the spool and is retried, so fixing
 *    the config is enough to recover.
 *  - A lock file stops two shippers from sending the same files.
 *  - Encrypted batch files (".batch.enc") are decrypted only in memory, and
 *    anything written back (kept lines, refused lines) is encrypted again
 *    while spool encryption is on.
 *
 * The directory is listed once and the list is worked through across
 * calls, refilled only when it runs out. Listing and sorting thousands of
 * files on every pass was the shipper's main cost on a large backlog.
 */
final class SpoolShipper
{
    public const FAILED_DIRECTORY = 'failed';

    /** Temporary files older than this were left by a crashed writer. */
    private const STALE_TEMP_SECONDS = 3600;

    /** @var array<string, list<string>> Directory to the files still to send, oldest first. */
    private array $queues = [];

    /**
     * @param  LineEncrypter|null  $encrypter  Reads encrypted batch files; also writes them when $encryptWrites is on.
     * @param  bool  $encryptWrites  Keep rewritten and refused batches encrypted (spool.encrypt).
     */
    public function __construct(
        private readonly int $maxRecords = 1000,
        private readonly ?LineEncrypter $encrypter = null,
        private readonly bool $encryptWrites = false,
    ) {}

    public function shipOnce(string $directory, Destination $destination): ShipResult
    {
        if (! is_dir($directory)) {
            return new ShipResult;
        }

        [$lock] = Quietly::run(static fn () => fopen($directory.DIRECTORY_SEPARATOR.'.lock', 'cb'));

        if (! is_resource($lock)) {
            return new ShipResult(error: "cannot open the lock file in {$directory}");
        }

        try {
            if (! flock($lock, LOCK_EX | LOCK_NB)) {
                return new ShipResult(error: 'another shipper is working on this destination');
            }

            return $this->shipLocked($directory, $destination);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Spooled batch files waiting to be sent, plain and encrypted, oldest first.
     *
     * @return list<string> Full paths.
     */
    public static function pendingFiles(string $directory): array
    {
        $files = [
            ...(glob($directory.DIRECTORY_SEPARATOR.'*'.SpoolDestination::EXTENSION, GLOB_NOSORT) ?: []),
            ...(glob($directory.DIRECTORY_SEPARATOR.'*'.SpoolDestination::ENCRYPTED_EXTENSION, GLOB_NOSORT) ?: []),
        ];

        // Names start with a zero padded timestamp, so sorting by name sorts by age.
        usort($files, static fn (string $a, string $b): int => strcmp(basename($a), basename($b)));

        return $files;
    }

    private function shipLocked(string $directory, Destination $destination): ShipResult
    {
        if (($this->queues[$directory] ?? []) === []) {
            $this->removeStaleTemporaryFiles($directory);
            $this->queues[$directory] = self::pendingFiles($directory);
        }

        $taken = $this->takeBatch($directory, $destination);

        if ($taken === null) {
            return new ShipResult;
        }

        if ($taken instanceof ShipResult) {
            return $taken;
        }

        [$files, $lines, $quarantined] = $taken;

        try {
            $destination->send($lines);
        } catch (DestinationException $error) {
            return $this->handleFailure($directory, $destination, $files, $lines, $error, $quarantined);
        } catch (Throwable $error) {
            return new ShipResult(kept: count($lines), deadLettered: $quarantined, error: $error->getMessage());
        }

        $this->delete($files);
        $this->forget($directory, count($files));

        return new ShipResult(sent: count($lines), deadLettered: $quarantined);
    }

    /**
     * Read whole batch files from the front of the queue until the record limit is reached.
     *
     * Returns the files read, their lines and how many lines were set aside
     * as unreadable; or a result when nothing can be sent this pass; or null
     * when the spool is empty.
     *
     * @return array{0: list<string>, 1: list<string>, 2: int}|ShipResult|null
     */
    private function takeBatch(string $directory, Destination $destination): array|ShipResult|null
    {
        $files = [];
        $lines = [];
        $quarantined = 0;

        while (($this->queues[$directory] ?? []) !== [] && count($lines) < $this->maxRecords) {
            $file = $this->queues[$directory][count($files)] ?? null;

            if ($file === null) {
                break;
            }

            [$contents] = Quietly::run(static fn (): string|false => file_get_contents($file));

            if (! is_string($contents)) {
                // Gone (another shipper sent it) or unreadable: drop it from the list.
                array_splice($this->queues[$directory], count($files), 1);

                continue;
            }

            $fileLines = self::splitLines($contents);

            if (SpoolDestination::isEncryptedFile($file)) {
                $encrypter = $this->encrypter;

                if ($encrypter === null) {
                    // Send what was read before this file; the encrypted ones wait for a key.
                    if ($files !== []) {
                        break;
                    }

                    return new ShipResult(
                        kept: count($fileLines),
                        error: 'spool files are encrypted but no encryption key is configured; set LOGWARD_ENCRYPTION_KEY',
                    );
                }

                try {
                    $fileLines = array_map(static fn (string $line): string => $encrypter->decrypt($line)."\n", $fileLines);
                } catch (LogwardException $error) {
                    // Tampered, corrupt or written with a key that is gone: set the file aside, unchanged.
                    $quarantined += $this->quarantine($directory, $file, $destination->name());
                    array_splice($this->queues[$directory], count($files), 1);

                    continue;
                }
            }

            $files[] = $file;
            $lines = [...$lines, ...$fileLines];
        }

        if ($files !== []) {
            return [$files, $lines, $quarantined];
        }

        return $quarantined > 0
            ? new ShipResult(deadLettered: $quarantined, error: 'an encrypted spool file could not be decrypted and was moved to the failed folder')
            : null;
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $lines
     */
    private function handleFailure(string $directory, Destination $destination, array $files, array $lines, DestinationException $error, int $quarantined): ShipResult
    {
        $failed = $error->failedLines() ?? $lines;
        $sent = count($lines) - count($failed);
        $writer = $this->encryptWrites ? $this->encrypter : null;

        try {
            if ($error->isRejected()) {
                $failedDirectory = $directory.DIRECTORY_SEPARATOR.self::FAILED_DIRECTORY;
                SpoolDestination::ensureDirectory($failedDirectory, $destination->name());
                SpoolDestination::writeBatch($failedDirectory, SpoolDestination::newFileName($writer !== null), $failed, $destination->name(), $writer);
                $this->delete($files);
                $this->forget($directory, count($files));

                return new ShipResult(sent: $sent, deadLettered: $quarantined + count($failed), error: $error->getMessage());
            }

            if ($sent > 0) {
                // Keep only what was not delivered, under the oldest name so it goes first next time.
                $first = $files[0];
                $rewritten = SpoolDestination::renamedFor(basename($first), $writer !== null);
                SpoolDestination::writeBatch($directory, $rewritten, $failed, $destination->name(), $writer);

                $obsolete = array_slice($files, 1);

                if ($directory.DIRECTORY_SEPARATOR.$rewritten !== $first) {
                    $obsolete[] = $first;
                }

                $this->delete($obsolete);
                $this->forget($directory, count($files));
                array_unshift($this->queues[$directory], $directory.DIRECTORY_SEPARATOR.$rewritten);
            }
        } catch (DestinationException $writeError) {
            // Could not rewrite the spool; leaving every file means a resend at worst, never a loss.
            return new ShipResult(sent: $sent, kept: count($lines) - $sent, deadLettered: $quarantined, error: $writeError->getMessage());
        }

        return new ShipResult(sent: $sent, kept: count($failed), deadLettered: $quarantined, error: $error->getMessage());
    }

    /**
     * Move a file that cannot be read into the failed folder, as it is.
     *
     * @return int How many lines it held.
     */
    private function quarantine(string $directory, string $file, string $destination): int
    {
        $lines = count(self::splitLines((string) Quietly::run(static fn (): string|false => file_get_contents($file))[0]));

        try {
            $failedDirectory = $directory.DIRECTORY_SEPARATOR.self::FAILED_DIRECTORY;
            SpoolDestination::ensureDirectory($failedDirectory, $destination);
            Quietly::run(static fn (): bool => rename($file, $failedDirectory.DIRECTORY_SEPARATOR.basename($file)));
        } catch (DestinationException) {
            // Left where it is; it will be set aside on a later pass.
        }

        return $lines;
    }

    /**
     * @return list<string> Lines with their newline.
     */
    private static function splitLines(string $contents): array
    {
        $lines = [];

        foreach (explode("\n", rtrim($contents, "\n")) as $line) {
            if ($line !== '') {
                $lines[] = $line."\n";
            }
        }

        return $lines;
    }

    /**
     * Drop the first $count files from the directory's queue.
     */
    private function forget(string $directory, int $count): void
    {
        array_splice($this->queues[$directory], 0, $count);
    }

    /**
     * @param  list<string>  $files
     */
    private function delete(array $files): void
    {
        foreach ($files as $file) {
            Quietly::run(static fn (): bool => unlink($file));
        }
    }

    private function removeStaleTemporaryFiles(string $directory): void
    {
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*.tmp', GLOB_NOSORT) ?: [] as $file) {
            $modified = Quietly::run(static fn (): int|false => filemtime($file))[0];

            if ($modified !== false && $modified < time() - self::STALE_TEMP_SECONDS) {
                Quietly::run(static fn (): bool => unlink($file));
            }
        }
    }
}
