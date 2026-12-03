<?php

declare(strict_types=1);

namespace Logward\Processors;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Adds fixed fields such as app, env and host to every record's extra.
 *
 * The fields are resolved once when the channel is built, so this costs one
 * array union per record. Values already set on the record win, which lets
 * call sites override a field when they need to.
 */
final class ContextProcessor implements ProcessorInterface
{
    /**
     * @param  array<string, scalar|null>  $fields
     */
    public function __construct(private readonly array $fields) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $record->extra += $this->fields;

        return $record;
    }
}
