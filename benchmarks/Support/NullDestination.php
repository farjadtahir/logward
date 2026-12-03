<?php

declare(strict_types=1);

namespace Logward\Benchmarks\Support;

use Logward\Contracts\Destination;

/**
 * Accepts batches and does nothing, so benchmarks measure Logward, not I/O.
 */
final class NullDestination implements Destination
{
    public int $lines = 0;

    public function name(): string
    {
        return 'null';
    }

    public function send(array $lines): void
    {
        $this->lines += count($lines);
    }

    public function close(): void {}
}
