<?php

declare(strict_types=1);

namespace Logward\Config;

/**
 * Compiled form of one entry under "profiles": how much of each record is kept.
 *
 * Profiles let teams log less on hot paths (minimal) and more where it is
 * needed (full) without touching call sites.
 */
final class DetailProfile
{
    /**
     * @param  int  $maxMessageBytes  Message length cap in bytes; 0 means no cap.
     * @param  int  $traceFrames  How many stack frames to keep when traces are on.
     */
    public function __construct(
        public readonly string $name,
        public readonly bool $includeContext,
        public readonly bool $includeExtra,
        public readonly bool $includeTrace,
        public readonly int $traceFrames,
        public readonly int $maxMessageBytes,
    ) {}
}
