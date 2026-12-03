<?php

declare(strict_types=1);

namespace Logward;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Log\LogManager;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Logward\Channel\LogwardChannelFactory;
use Logward\Console\DecryptCommand;
use Logward\Console\GenerateKeyCommand;
use Logward\Console\ReplayCommand;
use Logward\Console\ShipCommand;
use Logward\Console\StatusCommand;
use Logward\Console\TestCommand;
use Logward\Console\VerifyCommand;
use Logward\Contracts\StateStore;
use Logward\Delivery\DestinationResolver;
use Logward\Destinations\DestinationRegistry;
use Logward\Exceptions\ConfigurationException;
use Logward\State\CacheStore;
use Logward\State\MemoryStore;
use Logward\Support\ConfigReader;
use Logward\Transport\HostPolicy;
use Logward\Transport\HttpDependencies;
use Monolog\Logger;
use Throwable;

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

        $this->app->singleton(StateStore::class, static fn (Container $app): StateStore => self::stateStore($app));

        $this->app->singleton(DestinationRegistry::class, static function (Container $app): DestinationRegistry {
            /** @var Config $config */
            $config = $app->make('config');
            $logward = $config->get('logward', []);

            return new DestinationRegistry(new HttpDependencies(
                $app->make(StateStore::class),
                HostPolicy::allowing((new ConfigReader(is_array($logward) ? $logward : [], 'logward'))->stringList('allowed_hosts')),
            ));
        });
        $this->app->singleton(DestinationResolver::class);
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
                ShipCommand::class,
                ReplayCommand::class,
                TestCommand::class,
                StatusCommand::class,
            ]);

            $this->registerAboutSection();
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

    /**
     * Where tokens and circuit state are shared: the store named in
     * logward.state_store, the default cache store when that is null, or
     * this process only when it is "memory" or no cache is available.
     *
     * @throws ConfigurationException When the named cache store does not exist.
     */
    private static function stateStore(Container $app): StateStore
    {
        /** @var Config $config */
        $config = $app->make('config');
        $store = $config->get('logward.state_store');

        if ($store === 'memory' || ! $app->bound('cache')) {
            return new MemoryStore;
        }

        /** @var CacheFactory $cache */
        $cache = $app->make('cache');

        try {
            return new CacheStore($cache->store(is_string($store) && $store !== '' ? $store : null));
        } catch (InvalidArgumentException $error) {
            throw new ConfigurationException(sprintf(
                'logward.state_store names the cache store "%s", which is not defined in config/cache.php.',
                is_string($store) ? $store : get_debug_type($store),
            ), 0, $error);
        }
    }

    /**
     * Adds a Logward section to "php artisan about".
     */
    private function registerAboutSection(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('Logward', function (): array {
            try {
                $resolver = $this->app->make(DestinationResolver::class);
                $section = [];

                foreach ($resolver->compiler()->channelNames() as $channel) {
                    $settings = $resolver->settings($channel);
                    $section["Channel {$channel}"] = sprintf(
                        '%s delivery, PII %s, to %s',
                        $settings->delivery->value,
                        $settings->redaction === null ? 'off' : $settings->redaction->mode->value,
                        implode(', ', array_keys($settings->destinations)),
                    );
                }

                return $section;
            } catch (Throwable $error) {
                return ['Config' => '<fg=red>'.$error->getMessage().'</>'];
            }
        });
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
