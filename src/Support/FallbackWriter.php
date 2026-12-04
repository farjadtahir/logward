<?php

declare(strict_types=1);

namespace Logward\Support;

use Closure;
use Logward\Config\ChannelSettings;
use Logward\Security\LineEncrypter;
use Throwable;

/**
 * Last line of defence when a destination fails.
 *
 * Failed batches are appended, unchanged, to a local fallback file so they
 * can be replayed later with "logward:replay". When the path contains
 * "{destination}", each destination gets its own file, so a replay sends
 * lines only to the destination they were meant for. With an encrypter,
 * every line is encrypted first and goes to "<path>.enc" instead, so plain
 * and encrypted lines never share a file; if encryption fails the batch is
 * dropped rather than written in plain text.
 * A short notice goes to PHP's error_log, rate
 * limited so a destination outage cannot flood stderr. Nothing in here ever
 * throws: if the fallback file also fails, the batch is dropped and the
 * notice says so.
 */
final class FallbackWriter
{
    public const DESTINATION_PLACEHOLDER = '{destination}';

    /** Added to the fallback path for files written encrypted. */
    public const ENCRYPTED_SUFFIX = '.enc';

    /** Minimum seconds between two error_log notices from one process. */
    private const NOTICE_INTERVAL = 60.0;

    private float $lastNoticeAt = 0.0;

    private int $suppressedNotices = 0;

    /** @var Closure(string): void */
    private readonly Closure $notifier;

    /**
     * @param  string|null  $path  Fallback file, or null to only send notices. May contain "{destination}".
     * @param  (Closure(string): void)|null  $notifier  Defaults to error_log; injectable for tests.
     * @param  LineEncrypter|null  $encrypter  Encrypts lines before they are written, when set.
     */
    public function __construct(
        private readonly ?string $path,
        ?Closure $notifier = null,
        private readonly ?LineEncrypter $encrypter = null,
    ) {
        $this->notifier = $notifier ?? static function (string $message): void {
            error_log($message);
        };
    }

    /**
     * The fallback writer for a channel, encrypting when the channel asks for it.
     */
    public static function forChannel(ChannelSettings $settings): self
    {
        return new self(
            $settings->fallbackPath,
            encrypter: $settings->fallbackEncrypt && $settings->fallbackKeys !== null
                ? new LineEncrypter($settings->fallbackKeys)
                : null,
        );
    }

    /**
     * Keep a batch that a destination could not deliver.
     *
     * @param  list<string>  $lines
     */
    public function write(array $lines, string $destination, Throwable $reason): void
    {
        $path = $this->path === null ? null : self::pathFor($this->path, $destination);

        if ($path !== null && $this->encrypter !== null) {
            $path = self::encryptedPath($path);
        }

        $payload = $path === null ? null : $this->payload($lines);
        $saved = $path !== null && $payload !== null && $this->append($path, $payload);

        $this->notify(sprintf(
            '[logward] destination "%s" failed (%s: %s). %d record(s) %s.',
            $destination,
            $reason::class,
            $reason->getMessage(),
            count($lines),
            $saved ? 'written to '.$path : 'dropped',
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

    /**
     * Where lines for a fallback file are kept when they are written encrypted.
     */
    public static function encryptedPath(string $path): string
    {
        return $path.self::ENCRYPTED_SUFFIX;
    }

    /**
     * The lines as they are written: unchanged, or each one encrypted.
     * Null when encryption failed, so nothing is written in plain text.
     *
     * @param  list<string>  $lines
     */
    private function payload(array $lines): ?string
    {
        if ($this->encrypter === null) {
            return implode('', $lines);
        }

        try {
            return implode('', array_map($this->encrypter->transform(...), $lines));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The fallback file for one destination. Characters that could change
     * the directory are replaced, so a destination name cannot escape it.
     */
    public static function pathFor(string $template, string $destination): string
    {
        return str_replace(
            self::DESTINATION_PLACEHOLDER,
            (string) preg_replace('/[^A-Za-z0-9_.\-]/', '_', $destination),
            $template,
        );
    }

    private function append(string $path, string $payload): bool
    {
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
