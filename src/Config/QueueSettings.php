<?php

declare(strict_types=1);

namespace Logward\Config;

/**
 * Where and how queued batches are processed.
 */
final class QueueSettings
{
    /**
     * @param  string|null  $connection  Queue connection, or null for the default.
     * @param  string|null  $queue  Queue name, or null for the connection's default.
     * @param  int  $tries  Attempts before a batch goes to the fallback file.
     * @param  list<int>  $backoff  Seconds to wait before each retry; the last value repeats.
     */
    public function __construct(
        public readonly ?string $connection = null,
        public readonly ?string $queue = null,
        public readonly int $tries = 5,
        public readonly array $backoff = [5, 30, 120, 300],
    ) {}

    /**
     * Seconds to wait after the given failed attempt (1 based).
     */
    public function backoffFor(int $attempt): int
    {
        if ($this->backoff === []) {
            return 0;
        }

        return $this->backoff[min($attempt, count($this->backoff)) - 1];
    }
}
