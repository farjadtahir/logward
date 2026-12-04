<?php

declare(strict_types=1);

namespace Logward\Facades;

use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Facade;
use LogicException;
use Logward\Channel\LogwardChannelFactory;
use Logward\Testing\LogwardFake;

/**
 * Entry point for testing an application that logs through Logward.
 *
 * Call Logward::fake() at the start of a test; the assertion methods below
 * are then available on the facade.
 *
 * @method static list<array<string, mixed>> records(?string $destination = null)
 * @method static list<string> lines(?string $destination = null)
 * @method static void assertLogged(string|(\Closure(array<string, mixed>): bool) $match, ?string $destination = null)
 * @method static void assertLoggedTimes(string|(\Closure(array<string, mixed>): bool) $match, int $times, ?string $destination = null)
 * @method static void assertNotLogged(string|(\Closure(array<string, mixed>): bool) $match, ?string $destination = null)
 * @method static void assertNothingLogged(?string $destination = null)
 * @method static void assertNeverSent(string $text)
 *
 * @see LogwardFake
 */
final class Logward extends Facade
{
    /**
     * Replaces every Logward destination with an in memory recorder.
     *
     * Log channels Laravel has already built are dropped, so the next log
     * call builds them again against the fake. Records buffered before this
     * call are still written to the real destinations.
     */
    public static function fake(): LogwardFake
    {
        $app = self::getFacadeApplication()
            ?? throw new LogicException('Logward::fake() needs a booted Laravel application.');

        /** @var LogwardChannelFactory $factory */
        $factory = $app->make(LogwardChannelFactory::class);

        $fake = new LogwardFake(static function () use ($factory): void {
            $factory->flushAll();
        });

        $factory->fake($fake);

        if ($app->resolved('log')) {
            /** @var LogManager $log */
            $log = $app->make('log');

            foreach (array_keys($log->getChannels()) as $channel) {
                $log->forgetChannel($channel);
            }
        }

        self::swap($fake);

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return LogwardFake::class;
    }
}
