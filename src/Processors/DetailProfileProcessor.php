<?php

declare(strict_types=1);

namespace Logward\Processors;

use Logward\Config\DetailProfile;
use Logward\Support\ThrowableNormalizer;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Applies a detail profile: trims the message and drops the parts of a
 * record the profile does not keep.
 *
 * It runs before redaction on purpose, so the redactor only spends time on
 * data that will actually be written. It also turns top level exceptions
 * into arrays, with or without traces depending on the profile, so the
 * exception message can be redacted like any other text.
 */
final class DetailProfileProcessor implements ProcessorInterface
{
    private const TRUNCATION_MARKER = ' [truncated]';

    /** @var array<string, true> */
    private readonly array $keptExtra;

    /**
     * @param  list<string>  $keptExtraKeys  Extra keys kept even when the profile drops extra,
     *                                       such as the request id from correlation.
     */
    public function __construct(private readonly DetailProfile $profile, array $keptExtraKeys = [])
    {
        $this->keptExtra = array_fill_keys($keptExtraKeys, true);
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(
            message: $this->trimMessage($record->message),
            context: $this->context($record->context),
            extra: $this->extra($record->extra),
        );
    }

    /**
     * @param  array<mixed>  $extra
     * @return array<mixed>
     */
    private function extra(array $extra): array
    {
        if ($this->profile->includeExtra) {
            return $extra;
        }

        return $this->keptExtra === [] || $extra === [] ? [] : array_intersect_key($extra, $this->keptExtra);
    }

    private function trimMessage(string $message): string
    {
        $limit = $this->profile->maxMessageBytes;

        if ($limit === 0 || strlen($message) <= $limit) {
            return $message;
        }

        // mb_strcut cuts on a byte budget without splitting a UTF-8 character.
        return mb_strcut($message, 0, $limit, 'UTF-8').self::TRUNCATION_MARKER;
    }

    /**
     * @param  array<mixed>  $context
     * @return array<mixed>
     */
    private function context(array $context): array
    {
        if (! $this->profile->includeContext) {
            // Even the leanest profile keeps a short exception summary, since
            // an error record without its exception is rarely useful.
            $exception = $context['exception'] ?? null;

            return $exception instanceof Throwable
                ? ['exception' => ThrowableNormalizer::normalize($exception, false, 0)]
                : [];
        }

        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $context[$key] = ThrowableNormalizer::normalize(
                    $value,
                    $this->profile->includeTrace,
                    $this->profile->traceFrames,
                );
            }
        }

        return $context;
    }
}
