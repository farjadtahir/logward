<?php

declare(strict_types=1);

namespace Logward\Tests\Fakes;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;

/**
 * In memory destination that records every batch and can be told to fail.
 */
final class FakeDestination implements Destination
{
    /** @var list<list<string>> */
    public array $batches = [];

    public bool $failing = false;

    public int $closed = 0;

    public function __construct(private readonly string $name = 'fake') {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        if ($this->failing) {
            throw DestinationException::deliveryFailed($this->name, 'simulated outage', retryable: true);
        }

        $this->batches[] = $lines;
    }

    public function close(): void
    {
        $this->closed++;
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return array_merge(...$this->batches ?: [[]]);
    }
}
