<?php

declare(strict_types=1);

namespace Logward\Processors;

use Illuminate\Container\Container;
use Logward\Correlation\RequestCorrelator;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Adds the signed in user to records when Laravel's Authenticated event
 * did not, which is the case for request guards such as Sanctum's.
 *
 * It only reads a user a guard has already loaded, so logging never
 * triggers an authentication query. Once found, the user also goes into
 * Context, so later records and dispatched jobs get it without this check.
 */
final class UserCorrelationProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly RequestCorrelator $correlator,
        private readonly string $field,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        if (array_key_exists($this->field, $record->extra)) {
            return $record;
        }

        // The current container, not a kept one: under Octane each request
        // runs in its own copy, with its own guards.
        $app = Container::getInstance();

        if (! $app->resolved('auth')) {
            return $record;
        }

        try {
            $auth = $app->make('auth');

            if (! $auth->hasResolvedGuards()) {
                return $record;
            }

            $guard = $auth->guard();
            $user = $guard->hasUser() ? $guard->user() : null;
            $value = $user === null ? null : $this->correlator->rememberUser($user);
        } catch (Throwable) {
            return $record;
        }

        return $value === null ? $record : $record->with(extra: [...$record->extra, $this->field => $value]);
    }
}
