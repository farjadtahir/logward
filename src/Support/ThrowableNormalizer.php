<?php

declare(strict_types=1);

namespace Logward\Support;

use Throwable;

/**
 * Converts exceptions into plain arrays before they reach redaction or a formatter.
 *
 * Doing this early has two benefits. Redaction can then see and clean the
 * exception message, which often carries emails or IDs. And stack frames are
 * written as "Class->method at file:line" only: frame arguments are never
 * included, because they are the most common way secrets leak into logs.
 */
final class ThrowableNormalizer
{
    /** How many previous exceptions to follow before stopping. */
    private const MAX_PREVIOUS = 3;

    /**
     * @return array<string, mixed>
     */
    public static function normalize(Throwable $throwable, bool $includeTrace, int $maxFrames, int $previousDepth = 0): array
    {
        $data = [
            'class' => $throwable::class,
            'message' => $throwable->getMessage(),
            'code' => $throwable->getCode(),
            'file' => $throwable->getFile().':'.$throwable->getLine(),
        ];

        if ($includeTrace) {
            $data['trace'] = self::frames($throwable, $maxFrames);
        }

        $previous = $throwable->getPrevious();

        if ($previous !== null && $previousDepth < self::MAX_PREVIOUS) {
            $data['previous'] = self::normalize($previous, $includeTrace, $maxFrames, $previousDepth + 1);
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    private static function frames(Throwable $throwable, int $maxFrames): array
    {
        $frames = [];

        foreach ($throwable->getTrace() as $index => $frame) {
            if ($index >= $maxFrames) {
                $frames[] = sprintf('... %d more', count($throwable->getTrace()) - $maxFrames);
                break;
            }

            $call = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
            $location = isset($frame['file']) ? $frame['file'].':'.($frame['line'] ?? 0) : '[internal]';
            $frames[] = $call.' at '.$location;
        }

        return $frames;
    }
}
