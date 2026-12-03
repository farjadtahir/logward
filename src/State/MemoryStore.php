<?php

declare(strict_types=1);

namespace Logward\State;

use Logward\Contracts\StateStore;

/**
 * State kept in this process only. Right for queue workers, Octane and
 * tests; under PHP-FPM it resets with every request.
 */
final class MemoryStore implements StateStore
{
    /** @var array<string, array{value: string, expires: float}> */
    private array $items = [];

    public function get(string $key): ?string
    {
        $item = $this->items[$key] ?? null;

        if ($item === null) {
            return null;
        }

        if ($item['expires'] <= microtime(true)) {
            unset($this->items[$key]);

            return null;
        }

        return $item['value'];
    }

    public function put(string $key, string $value, int $ttlSeconds): void
    {
        $this->items[$key] = ['value' => $value, 'expires' => microtime(true) + max(1, $ttlSeconds)];
    }

    public function forget(string $key): void
    {
        unset($this->items[$key]);
    }
}
