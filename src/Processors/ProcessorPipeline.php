<?php

declare(strict_types=1);

namespace Logward\Processors;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Runs processors in the exact order they were given.
 *
 * Monolog runs pushed processors last in, first out, which is easy to get
 * wrong. Logward's order matters (redaction must run last), so the whole
 * chain is pushed as one processor with an explicit order.
 */
final class ProcessorPipeline implements ProcessorInterface
{
    /**
     * @param  list<callable(LogRecord): LogRecord>  $processors
     */
    public function __construct(private readonly array $processors) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        foreach ($this->processors as $processor) {
            $record = $processor($record);
        }

        return $record;
    }

    public function count(): int
    {
        return count($this->processors);
    }
}
