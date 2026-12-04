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
    /** @var array<string, true> */
    private readonly array $hexIdKeys;

    /**
     * @param  list<string>  $hexIdKeys  Top level extra keys whose value is left untouched when it
     *                                   is a plain hex id (at most 64 characters), such as trace ids,
     *                                   so digit runs in them are never masked as card numbers.
     */
    public function __construct(private readonly Redactor $redactor, array $hexIdKeys = [])
    {
        $this->hexIdKeys = array_fill_keys($hexIdKeys, true);
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->redactor->redactString($record->message),
            context: $record->context === [] ? [] : $this->redactor->redactArray($record->context),
            extra: $record->extra === [] ? [] : $this->extra($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $extra
     * @return array<mixed>
     */
    private function extra(array $extra): array
    {
        $ids = [];

        foreach ($this->hexIdKeys as $key => $unused) {
            $value = $extra[$key] ?? null;

            if (is_string($value) && $value !== '' && strlen($value) <= 64 && ctype_xdigit($value)) {
                $ids[$key] = $value;
                unset($extra[$key]);
            }
        }

        return $ids === [] ? $this->redactor->redactArray($extra) : [...$this->redactor->redactArray($extra), ...$ids];
    }
}
