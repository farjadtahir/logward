<?php

declare(strict_types=1);

namespace Logward\Handlers;

use Logward\Formatters\JsonLinesFormatter;
use Logward\Support\FallbackWriter;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * The single Monolog handler behind a Logward channel.
 *
 * Each record is processed and formatted exactly once, then the same line is
 * handed to every destination buffer. Processors are attached to this
 * handler, not the logger, so records below the channel level are rejected
 * by isHandling() before any processing happens.
 */
final class LogwardHandler extends AbstractProcessingHandler
{
    /**
     * @param  list<DestinationBuffer>  $buffers
     */
    public function __construct(
        private readonly array $buffers,
        private readonly FallbackWriter $fallback,
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
    ) {
        parent::__construct($level, $bubble);
    }

    /**
     * Logging must never break the application, so anything thrown while
     * processing or formatting (usually a custom processor) is reported and
     * the record is dropped.
     */
    public function handle(LogRecord $record): bool
    {
        try {
            return parent::handle($record);
        } catch (Throwable $error) {
            $this->fallback->reportInternalError($error);

            return $this->bubble === false;
        }
    }

    /**
     * Send everything buffered, for example at the end of a request or job.
     */
    public function flush(): void
    {
        foreach ($this->buffers as $buffer) {
            $buffer->flush();
        }
    }

    public function close(): void
    {
        foreach ($this->buffers as $buffer) {
            $buffer->close();
        }

        parent::close();
    }

    /**
     * Called by long running workers between jobs; flush so nothing waits
     * for the next job to be written.
     */
    public function reset(): void
    {
        $this->flush();

        parent::reset();
    }

    protected function write(LogRecord $record): void
    {
        $line = $record->formatted;

        if (! is_string($line)) {
            return;
        }

        foreach ($this->buffers as $buffer) {
            $buffer->add($line);
        }
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new JsonLinesFormatter;
    }
}
