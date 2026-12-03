<?php

declare(strict_types=1);

namespace Logward\Config;

/**
 * When network destinations are sent to.
 *
 * Local file destinations are always written directly; the mode only
 * changes how batches reach network destinations.
 */
enum DeliveryMode: string
{
    /** Send from the PHP process, at flush time. Simplest; no extra moving parts. */
    case Direct = 'direct';

    /** Push each batch onto a Laravel queue; a queue worker sends it. */
    case Queue = 'queue';

    /** Write each batch to a local spool directory; "logward:ship" sends it. */
    case Spool = 'spool';
}
