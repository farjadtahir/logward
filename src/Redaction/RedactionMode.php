<?php

declare(strict_types=1);

namespace Logward\Redaction;

/**
 * What happens to a value once it is judged to be personal data.
 */
enum RedactionMode: string
{
    /** Replace the value with a fixed marker such as [REDACTED]. */
    case Mask = 'mask';

    /**
     * Replace the value with a short keyed hash. The same input always gives
     * the same hash, so records about one user can still be correlated
     * without storing who that user is.
     */
    case Hash = 'hash';

    /**
     * Drop sensitive keys entirely. Pattern matches inside free text are
     * masked instead, because cutting words out of a message would change
     * its meaning silently.
     */
    case Remove = 'remove';
}
