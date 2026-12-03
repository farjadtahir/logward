<?php

declare(strict_types=1);

namespace Logward\Handlers;

use Logward\Config\BufferSettings;
use Logward\Contracts\Destination;
use Logward\Contracts\LineTransformer;
use Logward\Exceptions\DestinationException;
use Logward\Support\FallbackWriter;
use Throwable;

/**
 * Collects formatted lines for one destination and sends them in batches.
 *
 * Batching is what keeps high volume logging cheap: one write or one HTTP
 * request per batch instead of per record. Memory is bounded by the byte
 * limit, and a failed batch is handed to the fallback writer instead of
 * being kept, so a dead destination can never make the buffer grow.
 *
 * Transformers (encryption, hash chain) run as lines are added, before
 * buffering. A batch that fails therefore reaches the fallback file in its
 * transformed form, so encrypted logs stay encrypted even there.
 */
final class DestinationBuffer
{
    /** @var list<string> */
    private array $lines = [];

    private int $count = 0;

    private int $bytes = 0;

    private float $lastFlushAt;

    /**
     * @param  list<LineTransformer>  $transformers  Applied to each line in order.
     */
    public function __construct(
        private readonly Destination $destination,
        private readonly BufferSettings $settings,
        private readonly FallbackWriter $fallback,
        private readonly array $transformers = [],
    ) {
        $this->lastFlushAt = microtime(true);
    }

    /**
     * Never throws. If a transformer fails, the record is dropped and
     * reported: writing it untransformed could leak plain text into an
     * encrypted log.
     */
    public function add(string $line): void
    {
        foreach ($this->transformers as $transformer) {
            try {
                $line = $transformer->transform($line);
            } catch (Throwable $error) {
                $this->fallback->reportInternalError($error);

                return;
            }
        }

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
            // After a partial failure only the undelivered lines are kept, so nothing is duplicated.
            $failed = $error instanceof DestinationException ? ($error->failedLines() ?? $lines) : $lines;

            $this->fallback->write($failed, $this->destination->name(), $error);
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
