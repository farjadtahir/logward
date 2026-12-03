<?php

declare(strict_types=1);

namespace Logward\Support;

use Closure;

/**
 * Runs a filesystem or PCRE call without letting PHP warnings escape.
 *
 * Laravel turns warnings into ErrorException, and a logger must never throw
 * into the host application. Instead of the @ operator (which hides the
 * reason), this captures the warning text so callers can put it in a
 * meaningful exception or fallback notice.
 */
final class Quietly
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return array{0: TResult, 1: string|null} The callback result and the captured warning, if any.
     */
    public static function run(Closure $callback): array
    {
        $warning = null;

        set_error_handler(static function (int $level, string $message) use (&$warning): bool {
            $warning = $message;

            return true;
        });

        try {
            return [$callback(), $warning];
        } finally {
            restore_error_handler();
        }
    }
}
