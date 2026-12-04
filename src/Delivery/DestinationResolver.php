<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Logward\Config\ChannelSettings;
use Logward\Config\ConfigCompiler;
use Logward\Config\SpoolSettings;
use Logward\Contracts\Destination;
use Logward\Destinations\DestinationRegistry;
use Logward\Exceptions\ConfigurationException;
use Logward\Support\FallbackWriter;
use Throwable;

/**
 * Builds and caches the real destinations of each channel, for code that
 * runs outside a logging call: queue workers, "logward:ship",
 * "logward:replay" and "logward:test".
 *
 * Destinations are kept for the life of the process, so a long running
 * worker reuses connections and tokens between batches.
 */
final class DestinationResolver
{
    /** @var array<string, ChannelSettings> */
    private array $settings = [];

    /** @var array<string, Destination> */
    private array $destinations = [];

    /** @var array<string, FallbackWriter> */
    private array $fallbacks = [];

    public function __construct(
        private readonly Container $app,
        private readonly DestinationRegistry $registry,
    ) {}

    /**
     * A compiler for the current config. Cheap; config is read, not compiled, here.
     */
    public function compiler(): ConfigCompiler
    {
        /** @var Repository $config */
        $config = $this->app->make('config');

        return self::compilerFor($config);
    }

    /**
     * A compiler for the given config, without building any destinations.
     * Used where config must be read early, such as in the service
     * provider's boot, before tests or the app have swapped in their own
     * registry or state store.
     */
    public static function compilerFor(Repository $config): ConfigCompiler
    {
        $logward = $config->get('logward', []);
        $appKey = $config->get('app.key');

        return new ConfigCompiler(
            is_array($logward) ? $logward : [],
            is_string($appKey) && $appKey !== '' ? $appKey : null,
            self::storagePath('logs/logward-fallback-'.FallbackWriter::DESTINATION_PLACEHOLDER.'.log'),
        );
    }

    /**
     * @throws ConfigurationException
     */
    public function settings(string $channel): ChannelSettings
    {
        return $this->settings[$channel] ??= $this->compiler()->compile(['channel' => $channel]);
    }

    /**
     * The real destination, never a queue or spool wrapper.
     *
     * @throws ConfigurationException
     */
    public function destination(string $channel, string $name): Destination
    {
        $key = $channel."\0".$name;

        if (! isset($this->destinations[$key])) {
            $config = $this->settings($channel)->destinations[$name] ?? throw ConfigurationException::unknownDestination($name, $channel);
            $this->destinations[$key] = $this->registry->make($name, $config);
        }

        return $this->destinations[$key];
    }

    /**
     * @throws ConfigurationException
     */
    public function fallback(string $channel): FallbackWriter
    {
        return $this->fallbacks[$channel] ??= new FallbackWriter($this->settings($channel)->fallbackPath);
    }

    /**
     * @throws ConfigurationException
     */
    public function spool(): SpoolSettings
    {
        return $this->compiler()->spool(self::storagePath('logward/spool'));
    }

    /**
     * Close every destination and forget compiled settings, so the next
     * use picks up changed config.
     */
    public function reset(): void
    {
        foreach ($this->destinations as $destination) {
            try {
                $destination->close();
            } catch (Throwable) {
                // Closing is best effort.
            }
        }

        $this->settings = [];
        $this->destinations = [];
        $this->fallbacks = [];
    }

    private static function storagePath(string $path): ?string
    {
        return function_exists('storage_path') ? storage_path($path) : null;
    }
}
