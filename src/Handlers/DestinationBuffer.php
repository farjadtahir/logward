<?php

declare(strict_types=1);

namespace Logward\Handlers;

use Logward\Config\BufferSettings;
use Logward\Contracts\Destination;
use Logward\Support\FallbackWriter;
use Throwable;

/**
 * Collects formatted lines for one destination and sends them in batches.
 *
 * Batching is what keeps high volume logging cheap: one write or one HTTP
 * request per batch instead of per record. Memory is bounded by the byte
 * limit, and a failed batch is handed to the fallback writer instead of
 * being kept, so a dead destination can never make the buffer grow.
 */
final class DestinationBuffer
{
    /** @var list<string> */
    private array $lines = [];

    private int $count = 0;

    private int $bytes = 0;

    private float $lastFlushAt;

    public function __construct(
        private readonly Destination $destination,
        private readonly BufferSettings $settings,
        private readonly FallbackWriter $fallback,
    ) {
        $this->lastFlushAt = microtime(true);
    }

    public function add(string $line): void
    {
        $this->lines[] = $line;
        $this->count++;
        $this->bytes += strlen($line);

        if ($this->count >= $this->settings->maxRecords
            || $this->bytes >= $this->settings->maxBytes
            || $this->intervalElapsed()) {
            $this->flush();
        }
    }

    /**
     * Send everything buffered. Never throws.
     */
    public function flush(): void
    {
        $this->lastFlushAt = microtime(true);

        if ($this->count === 0) {
            return;
        }

        // Swap the buffer out first so a failure, or a destination that logs
        // through Logward by mistake, can never resend or loop on this batch.
        $lines = $this->lines;
        $this->lines = [];
        $this->count = 0;
        $this->bytes = 0;

        try {
            $this->destination->send($lines);
        } catch (Throwable $error) {
            $this->fallback->write($lines, $this->destination->name(), $error);
        }
    }

    /**
     * Flush and release the destination. Never throws.
     */
    public function close(): void
    {
        $this->flush();

        try {
            $this->destination->close();
        } catch (Throwable $error) {
            $this->fallback->reportInternalError($error);
        }
    }

    public function pendingCount(): int
    {
        return $this->count;
    }

    private function intervalElapsed(): bool
    {
        return $this->settings->flushIntervalSeconds > 0
            && microtime(true) - $this->lastFlushAt >= $this->settings->flushIntervalSeconds;
    }
}
