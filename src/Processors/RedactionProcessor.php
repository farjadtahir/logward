<?php

declare(strict_types=1);

namespace Logward\Processors;

use Logward\Redaction\Redactor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Monolog adapter around the Redactor.
 *
 * Redaction is a processor, not a formatter, so every destination receives
 * already clean data no matter which formatter it uses. It is only added to
 * a channel when PII is enabled, so disabled channels pay nothing.
 */
final class RedactionProcessor implements ProcessorInterface
{
    public function __construct(private readonly Redactor $redactor) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactor->redactString($record->message),
            context: $record->context === [] ? [] : $this->redactor->redactArray($record->context),
            extra: $record->extra === [] ? [] : $this->redactor->redactArray($record->extra),
        );
    }
}
