<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Illuminate\Contracts\Bus\Dispatcher;
use Logward\Config\QueueSettings;
use Logward\Contracts\Destination;

/**
 * Stands in for a network destination in queue mode: each batch becomes a
 * ShipLogBatch job and a queue worker sends it.
 *
 * Mind your queue driver's payload limit. Amazon SQS, for example, accepts
 * 256 KB per message, so keep the channel's transport.batch_bytes well
 * under that.
 */
final class QueueDestination implements Destination
{
    public function __construct(
        private readonly string $name,
        private readonly string $channel,
        private readonly QueueSettings $settings,
        private readonly Dispatcher $bus,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        if ($lines === []) {
            return;
        }

        // A failure to dispatch (queue down) throws, and the buffer moves the batch to the fallback file.
        $this->bus->dispatch(ShipLogBatch::make($this->channel, $this->name, $lines, $this->settings, $this->settings->tries));
    }

    public function close(): void {}
}
