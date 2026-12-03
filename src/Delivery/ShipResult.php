<?php

declare(strict_types=1);

namespace Logward\Delivery;

/**
 * What one shipping pass did for one destination.
 */
final class ShipResult
{
    /**
     * @param  int  $sent  Lines delivered.
     * @param  int  $kept  Lines left in the spool to try again later.
     * @param  int  $deadLettered  Lines the service refused, moved to the failed folder.
     * @param  string|null  $error  Why the pass stopped early, if it did.
     */
    public function __construct(
        public readonly int $sent = 0,
        public readonly int $kept = 0,
        public readonly int $deadLettered = 0,
        public readonly ?string $error = null,
    ) {}

    public function isIdle(): bool
    {
        return $this->sent === 0 && $this->kept === 0 && $this->deadLettered === 0 && $this->error === null;
    }
}
