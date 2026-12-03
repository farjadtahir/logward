<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;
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
 */
final class SpoolShipper
{
    public const FAILED_DIRECTORY = 'failed';

    /** Temporary files older than this were left by a crashed writer. */
    private const STALE_TEMP_SECONDS = 3600;

    public function __construct(private readonly int $maxRecords = 1000) {}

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
     * Spooled batch files waiting to be sent, oldest first.
     *
     * @return list<string> Full paths.
     */
    public static function pendingFiles(string $directory): array
    {
        $files = glob($directory.DIRECTORY_SEPARATOR.'*'.SpoolDestination::EXTENSION, GLOB_NOSORT) ?: [];
        sort($files, SORT_STRING);

        return $files;
    }

    private function shipLocked(string $directory, Destination $destination): ShipResult
    {
        $this->removeStaleTemporaryFiles($directory);

        [$files, $lines] = $this->takeBatch($directory);

        if ($files === []) {
            return new ShipResult;
        }

        try {
            $destination->send($lines);
        } catch (DestinationException $error) {
            return $this->handleFailure($directory, $destination, $files, $lines, $error);
        } catch (Throwable $error) {
            return new ShipResult(kept: count($lines), error: $error->getMessage());
        }

        $this->delete($files);

        return new ShipResult(sent: count($lines));
    }

    /**
     * Read whole batch files, oldest first, until the record limit is reached.
     *
     * @return array{0: list<string>, 1: list<string>} The files read and their lines.
     */
    private function takeBatch(string $directory): array
    {
        $files = [];
        $lines = [];

        foreach (self::pendingFiles($directory) as $file) {
            [$contents] = Quietly::run(static fn (): string|false => file_get_contents($file));

            if (! is_string($contents)) {
                continue;
            }

            $files[] = $file;

            foreach (explode("\n", rtrim($contents, "\n")) as $line) {
                if ($line !== '') {
                    $lines[] = $line."\n";
                }
            }

            if (count($lines) >= $this->maxRecords) {
                break;
            }
        }

        return [$files, $lines];
    }

    /**
     * @param  list<string>  $files
     * @param  list<string>  $lines
     */
    private function handleFailure(string $directory, Destination $destination, array $files, array $lines, DestinationException $error): ShipResult
    {
        $failed = $error->failedLines() ?? $lines;
        $sent = count($lines) - count($failed);

        try {
            if ($error->isRejected()) {
                $failedDirectory = $directory.DIRECTORY_SEPARATOR.self::FAILED_DIRECTORY;
                SpoolDestination::ensureDirectory($failedDirectory, $destination->name());
                SpoolDestination::writeBatch($failedDirectory, SpoolDestination::newFileName(), $failed, $destination->name());
                $this->delete($files);

                return new ShipResult(sent: $sent, deadLettered: count($failed), error: $error->getMessage());
            }

            if ($sent > 0) {
                // Keep only what was not delivered, under the oldest name so it goes first next time.
                SpoolDestination::writeBatch($directory, basename($files[0]), $failed, $destination->name());
                $this->delete(array_slice($files, 1));
            }
        } catch (DestinationException $writeError) {
            // Could not rewrite the spool; leaving every file means a resend at worst, never a loss.
            return new ShipResult(sent: $sent, kept: count($lines) - $sent, error: $writeError->getMessage());
        }

        return new ShipResult(sent: $sent, kept: count($failed), error: $error->getMessage());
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
