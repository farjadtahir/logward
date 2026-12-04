<?php

declare(strict_types=1);

namespace Logward\Transport;

use Closure;
use Logward\Contracts\StateStore;

/**
 * Stops sending to a destination that keeps failing, for a cooldown period.
 *
 * While open, batches go straight to the fallback file without any network
 * call, so an outage costs nothing per request. After the cooldown one
 * batch is allowed through; if it fails the circuit opens again at once,
 * and if it succeeds the failure count resets.
 *
 * State lives in a StateStore so that, with a shared cache, every PHP
 * worker agrees on whether the destination is down. The counter update is
 * not atomic across workers; being off by one failure is harmless here.
 */
final class CircuitBreaker
{
    /** Longest the server can keep the circuit open with Retry-After. */
    private const MAX_OPEN_SECONDS = 300;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /**
     * @param  string  $key  Unique per destination, for example "circuit:datadog".
     * @param  int  $threshold  Consecutive failed batches before opening.
     * @param  (Closure(): float)|null  $clock  Current time in seconds; injectable for tests.
     */
    public function __construct(
        private readonly StateStore $store,
        private readonly string $key,
        private readonly int $threshold = 5,
        private readonly int $cooldownSeconds = 30,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function allows(): bool
    {
        $openUntil = $this->store->get($this->key.':open_until');

        return $openUntil === null || ($this->clock)() >= (float) $openUntil;
    }

    /**
     * Seconds until requests are allowed again, or null when the breaker is
     * closed. Only reads the state, for health checks.
     */
    public function secondsUntilClosed(): ?int
    {
        $openUntil = $this->store->get($this->key.':open_until');

        if ($openUntil === null) {
            return null;
        }

        $left = (float) $openUntil - ($this->clock)();

        return $left > 0 ? (int) ceil($left) : null;
    }

    public function recordSuccess(): void
    {
        // Only write when there is something to clear, to keep the happy path to one read.
        if ($this->store->get($this->key.':failures') !== null) {
            $this->store->forget($this->key.':failures');
        }
    }

    public function recordFailure(): void
    {
        $failures = (int) ($this->store->get($this->key.':failures') ?? 0) + 1;

        if ($failures >= $this->threshold) {
            $this->openFor($this->cooldownSeconds);

            return;
        }

        $this->store->put($this->key.':failures', (string) $failures, $this->cooldownSeconds * 4);
    }

    /**
     * Open now, for example because the server sent a long Retry-After.
     */
    public function openFor(float $seconds): void
    {
        $seconds = (int) ceil(min(self::MAX_OPEN_SECONDS, max(1, $seconds)));

        $this->store->put($this->key.':open_until', (string) (($this->clock)() + $seconds), $seconds);

        // Half open: one more failure after the cooldown reopens immediately.
        $this->store->put($this->key.':failures', (string) max(0, $this->threshold - 1), $seconds * 4);
    }
}
