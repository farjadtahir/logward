<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Closure;
use Logward\Contracts\Destination;
use Logward\Exceptions\ConfigurationException;
use Logward\Transport\HttpDependencies;

/**
 * Maps driver names ("file", "azure_monitor", "datadog", "http") to factories.
 *
 * Applications add their own destinations from a service provider:
 *
 *     $this->app->make(DestinationRegistry::class)->extend('kafka',
 *         fn (string $name, array $config) => new KafkaDestination($name, $config));
 *
 * and then use 'driver' => 'kafka' under "destinations" in config/logward.php.
 */
final class DestinationRegistry
{
    /** Keys every destination may have, whatever its driver. */
    public const COMMON_KEYS = ['driver', 'encrypt', 'hash_chain'];

    /** @var array<string, Closure(string, array<string, mixed>): Destination> */
    private array $factories = [];

    /**
     * @param  HttpDependencies|null  $http  Needed for the network drivers; without it only "file" is available.
     */
    public function __construct(?HttpDependencies $http = null)
    {
        $this->extend('file', static fn (string $name, array $config): Destination => LocalFileDestination::fromConfig($name, $config));

        if ($http === null) {
            return;
        }

        $this->extend('azure_monitor', static fn (string $name, array $config): Destination => AzureMonitorDestination::fromConfig($name, $config, $http));
        $this->extend('datadog', static fn (string $name, array $config): Destination => DatadogDestination::fromConfig($name, $config, $http));
        $this->extend('elasticsearch', static fn (string $name, array $config): Destination => ElasticsearchDestination::fromConfig($name, $config, $http));
        $this->extend('opensearch', static fn (string $name, array $config): Destination => ElasticsearchDestination::fromConfig($name, $config, $http));
        $this->extend('cloudwatch', static fn (string $name, array $config): Destination => CloudWatchDestination::fromConfig($name, $config, $http));
        $this->extend('splunk', static fn (string $name, array $config): Destination => SplunkDestination::fromConfig($name, $config, $http));
        $this->extend('loki', static fn (string $name, array $config): Destination => LokiDestination::fromConfig($name, $config, $http));
        $this->extend('http', static fn (string $name, array $config): Destination => HttpDestination::fromConfig($name, $config, $http));
    }

    /**
     * Register or replace a driver.
     *
     * @param  Closure(string, array<string, mixed>): Destination  $factory
     */
    public function extend(string $driver, Closure $factory): void
    {
        $this->factories[$driver] = $factory;
    }

    public function has(string $driver): bool
    {
        return isset($this->factories[$driver]);
    }

    /**
     * Build a destination from its config entry.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    public function make(string $name, array $config): Destination
    {
        $driver = $config['driver'] ?? null;

        if (! is_string($driver) || $driver === '') {
            throw ConfigurationException::invalidValue("destinations.{$name}.driver", 'a driver name', $driver);
        }

        $factory = $this->factories[$driver] ?? throw ConfigurationException::unknownDriver($driver, $name);

        return $factory($name, $config);
    }
}
