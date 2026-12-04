<?php

declare(strict_types=1);

namespace Logward\Contracts;

/**
 * Small key value store for state that should outlive one PHP request:
 * Azure access tokens and circuit breaker state.
 *
 * Under PHP-FPM every request starts with empty memory, so keeping this in
 * a shared cache is what stops each request from fetching a new token or
 * hammering a destination that is known to be down.
 *
 * Implementations must never throw. A store that is unavailable behaves
 * like an empty one, which is always safe here.
 */
interface StateStore
{
    public function get(string $key): ?string;

    public function put(string $key, string $value, int $ttlSeconds): void;

    public function forget(string $key): void;

    /**
     * Add to a counter and return its new value, creating it with the given
     * lifetime if it does not exist yet. Must be atomic where the backing
     * store allows it, because several workers count together.
     *
     * @return int|null The new value, or null when the store is unavailable.
     */
    public function increment(string $key, int $by, int $ttlSeconds): ?int;
}
