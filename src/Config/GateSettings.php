<?php

declare(strict_types=1);

namespace Logward\Config;

/**
 * Volume controls applied before a record is processed.
 */
final class GateSettings
{
    /**
     * @param  array<int, float>  $sampling  Monolog level value => share of records kept, from 0 to 1.
     * @param  int  $rateLimit  Most records per second per process; 0 means no limit.
     * @param  bool  $dedupe  Fold consecutive identical records into one summary.
     * @param  bool  $sharedRateLimit  Count the rate limit across every worker through the state store.
     */
    public function __construct(
        public readonly array $sampling = [],
        public readonly int $rateLimit = 0,
        public readonly bool $dedupe = false,
        public readonly bool $sharedRateLimit = false,
    ) {}

    public function isActive(): bool
    {
        return $this->sampling !== [] || $this->rateLimit > 0 || $this->dedupe;
    }
}
