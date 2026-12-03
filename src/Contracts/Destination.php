<?php

declare(strict_types=1);

namespace Logward\Contracts;

use Logward\Exceptions\DestinationException;

/**
 * A place that formatted log lines are delivered to.
 *
 * Implementations receive whole batches so that network destinations can
 * send one request per flush and file destinations can issue one write.
 * They should keep expensive resources (file handles, HTTP clients, tokens)
 * open between batches and release them in close().
 */
interface Destination
{
    /**
     * The name this destination has in config/logward.php, used in error
     * messages and fallback notices.
     */
    public function name(): string;

    /**
     * Deliver a batch of formatted lines.
     *
     * @param  list<string>  $lines  Each line is fully formatted and ends with "\n".
     *
     * @throws DestinationException When the batch could not be delivered.
     */
    public function send(array $lines): void;

    /**
     * Release any open resources. Must be safe to call more than once.
     */
    public function close(): void;
}
