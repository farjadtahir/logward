<?php

declare(strict_types=1);

namespace Logward\Destinations;

/**
 * How the local file destination splits its output over time.
 */
enum FileRotation: string
{
    /** Always write to the configured path. Pair with logrotate or similar. */
    case None = 'none';

    /** Write to name-YYYY-MM-DD.ext (UTC) and keep a limited number of days. */
    case Daily = 'daily';
}
