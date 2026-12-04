<?php

declare(strict_types=1);

namespace Logward\Testing;

use Logward\Contracts\Destination;

/**
 * Keeps every line it receives in memory. Used by Logward::fake() in place
 * of each real destination.
 */
final class RecordingDestination implements Destination
{
    /** @var list<string> */
    private array $lines = [];

    /**
     * @param  string  $channel  The Logward channel (config/logward.php) the destination belongs to.
     */
    public function __construct(
        public readonly string $channel,
        private readonly string $name,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        array_push($this->lines, ...$lines);
    }

    public function close(): void {}

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->lines;
    }
}
