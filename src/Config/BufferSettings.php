<?php

declare(strict_types=1);

namespace Logward\Config;

/**
 * Limits that decide when a destination buffer is flushed.
 *
 * Whichever limit is reached first triggers the flush, so memory per
 * destination is bounded by maxBytes plus one record.
 */
final class BufferSettings
{
    /**
     * @param  int  $maxRecords  Flush after this many records. 1 disables buffering.
     * @param  int  $maxBytes  Flush once buffered lines reach this many bytes.
     * @param  float  $flushIntervalSeconds  Flush on the next record once this much time has passed; 0 disables.
     */
    public function __construct(
        public readonly int $maxRecords,
        public readonly int $maxBytes,
        public readonly float $flushIntervalSeconds,
    ) {}
}
