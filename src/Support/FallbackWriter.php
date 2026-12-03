<?php

declare(strict_types=1);

namespace Logward\Support;

use Closure;
use Throwable;

/**
 * Last line of defence when a destination fails.
 *
 * Failed batches are appended, unchanged, to a local fallback file so they
 * can be replayed later. A short notice goes to PHP's error_log, rate
 * limited so a destination outage cannot flood stderr. Nothing in here ever
 * throws: if the fallback file also fails, the batch is dropped and the
 * notice says so.
 */
final class FallbackWriter
{
    /** Minimum seconds between two error_log notices from one process. */
    private const NOTICE_INTERVAL = 60.0;

    private float $lastNoticeAt = 0.0;

    private int $suppressedNotices = 0;

    /** @var Closure(string): void */
    private readonly Closure $notifier;

    /**
     * @param  string|null  $path  Fallback file, or null to only send notices.
     * @param  (Closure(string): void)|null  $notifier  Defaults to error_log; injectable for tests.
     */
    public function __construct(
        private readonly ?string $path,
        ?Closure $notifier = null,
    ) {
        $this->notifier = $notifier ?? static function (string $message): void {
            error_log($message);
        };
    }

    /**
     * Keep a batch that a destination could not deliver.
     *
     * @param  list<string>  $lines
     */
    public function write(array $lines, string $destination, Throwable $reason): void
    {
        $saved = $this->path !== null && $this->append(implode('', $lines));

        $this->notify(sprintf(
            '[logward] destination "%s" failed (%s: %s). %d record(s) %s.',
            $destination,
            $reason::class,
            $reason->getMessage(),
            count($lines),
            $saved ? 'written to '.$this->path : 'dropped',
        ));
    }

    /**
     * Report an error inside Logward itself, for example a custom processor
     * that threw. The record is lost, but the host application keeps running.
     */
    public function reportInternalError(Throwable $error): void
    {
        $this->notify(sprintf('[logward] a record was dropped (%s: %s).', $error::class, $error->getMessage()));
    }

    private function append(string $payload): bool
    {
        $path = $this->path;

        if ($path === null) {
            return false;
        }

        [$written] = Quietly::run(static function () use ($path, $payload): int|false {
            $directory = dirname($path);

            if (! is_dir($directory)) {
                mkdir($directory, 0775, true);
            }

            return file_put_contents($path, $payload, FILE_APPEND | LOCK_EX);
        });

        return $written === strlen($payload);
    }

    private function notify(string $message): void
    {
        $now = microtime(true);

        if ($now - $this->lastNoticeAt < self::NOTICE_INTERVAL) {
            $this->suppressedNotices++;

            return;
        }

        if ($this->suppressedNotices > 0) {
            $message .= sprintf(' %d similar notice(s) suppressed.', $this->suppressedNotices);
        }

        $this->lastNoticeAt = $now;
        $this->suppressedNotices = 0;

        try {
            ($this->notifier)($message);
        } catch (Throwable) {
            // Nowhere left to report to.
        }
    }
}
