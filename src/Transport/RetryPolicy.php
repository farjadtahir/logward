<?php

declare(strict_types=1);

namespace Logward\Transport;

/**
 * How many times to try a request and how long to wait in between.
 *
 * Waits grow exponentially with random jitter, so many workers that failed
 * together do not all retry at the same moment. The total wait is capped
 * low on purpose: retries happen while PHP is flushing logs, and a long
 * wait there holds a worker. Anything that needs a longer pause goes to
 * the fallback file and the circuit breaker instead.
 */
final class RetryPolicy
{
    /**
     * @param  int  $maxAttempts  Total tries, including the first. 1 disables retries.
     * @param  int  $baseDelayMs  Wait before the second try, before jitter.
     * @param  int  $maxDelayMs  Longest single wait. A Retry-After longer than this ends retrying.
     */
    public function __construct(
        public readonly int $maxAttempts = 3,
        public readonly int $baseDelayMs = 200,
        public readonly int $maxDelayMs = 2000,
    ) {}

    /**
     * Milliseconds to wait before the next try, or null to stop trying.
     *
     * @param  int  $attempt  The try that just failed, starting at 1.
     * @param  float|null  $retryAfterSeconds  What the server asked for, if anything.
     */
    public function delayMs(int $attempt, ?float $retryAfterSeconds = null): ?int
    {
        if ($attempt >= $this->maxAttempts) {
            return null;
        }

        if ($retryAfterSeconds !== null) {
            $wait = (int) ceil($retryAfterSeconds * 1000);

            return $wait <= $this->maxDelayMs ? max(0, $wait) : null;
        }

        $ceiling = (int) min($this->maxDelayMs, $this->baseDelayMs * (2 ** ($attempt - 1)));

        // "Equal jitter": at least half the ceiling, so retries never come back instantly.
        return random_int(intdiv($ceiling, 2), max(intdiv($ceiling, 2), $ceiling));
    }
}
