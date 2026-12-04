<?php

declare(strict_types=1);

namespace Logward\State;

use Illuminate\Contracts\Cache\Repository;
use Logward\Contracts\StateStore;
use Throwable;

/**
 * State kept in one of the application's Laravel cache stores, shared by
 * every PHP process that uses that store.
 *
 * Errors from the cache (Redis down, database locked) are swallowed: the
 * store then acts empty, which means a token is fetched again or the
 * circuit stays closed. Both are safe.
 */
final class CacheStore implements StateStore
{
    private const PREFIX = 'logward:';

    public function __construct(private readonly Repository $cache) {}

    public function get(string $key): ?string
    {
        try {
            $value = $this->cache->get(self::PREFIX.$key);

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        try {
            $this->cache->put(self::PREFIX.$key, $value, max(1, $ttlSeconds));
        } catch (Throwable) {
            // Acting as if nothing was stored is safe.
        }
    }

    public function forget(string $key): void
    {
        try {
            $this->cache->forget(self::PREFIX.$key);
        } catch (Throwable) {
            // See put().
        }
    }

    public function increment(string $key, int $by, int $ttlSeconds): ?int
    {
        try {
            // add() creates the counter with an expiry only if it is missing
            // (atomic on Redis, Memcached and the database store), so the
            // following increment never leaves a key that lives forever.
            $this->cache->add(self::PREFIX.$key, 0, max(1, $ttlSeconds));
            $value = $this->cache->increment(self::PREFIX.$key, $by);

            return is_int($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
