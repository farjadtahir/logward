<?php

declare(strict_types=1);

namespace Logward;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use Logward\Channel\LogwardChannelFactory;
use Logward\Console\DecryptCommand;
use Logward\Console\GenerateKeyCommand;
use Logward\Console\VerifyCommand;
use Logward\Destinations\DestinationRegistry;
use Monolog\Logger;

/**
 * Registers the "logward" log driver and the hooks that flush its buffers.
 */
final class LogwardServiceProvider extends ServiceProvider
{
    /**
     * Moments when buffered lines should be written out. Class names are
     * strings so the queue and Octane packages stay optional.
     */
    private const FLUSH_EVENTS = [
        'Illuminate\Queue\Events\JobProcessed',
        'Illuminate\Queue\Events\JobFailed',
        'Illuminate\Queue\Events\JobExceptionOccurred',
        'Laravel\Octane\Events\RequestTerminated',
        'Laravel\Octane\Events\TaskTerminated',
        'Laravel\Octane\Events\TickTerminated',
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/logward.php', 'logward');

        $this->app->singleton(DestinationRegistry::class);
        $this->app->singleton(LogwardChannelFactory::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/logward.php' => $this->app->configPath('logward.php'),
            ], 'logward-config');

            $this->commands([
                GenerateKeyCommand::class,
                DecryptCommand::class,
                VerifyCommand::class,
            ]);
        }

        $this->callAfterResolving('log', static function (LogManager $log): void {
            // Not static: LogManager rebinds this closure to itself, which a static closure refuses.
            $log->extend('logward', function (Container $app, array $config): Logger {
                /** @var array<mixed> $config */
                return $app->make(LogwardChannelFactory::class)($config);
            });
        });

        $this->registerFlushHooks();
    }

    private function registerFlushHooks(): void
    {
        $flush = function (): void {
            // Only flush if a Logward channel was actually built in this process.
            if ($this->app->resolved(LogwardChannelFactory::class)) {
                $this->app->make(LogwardChannelFactory::class)->flushAll();
            }
        };

        $this->app->terminating($flush);

        $this->callAfterResolving('events', static function (Dispatcher $events) use ($flush): void {
            $events->listen(self::FLUSH_EVENTS, $flush);
        });
    }
}
