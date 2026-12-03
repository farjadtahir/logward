<?php

declare(strict_types=1);

namespace Logward\Transport;

use Closure;
use Logward\Contracts\HttpClient;
use Logward\Contracts\StateStore;

/**
 * What HTTP destinations need from the outside world, gathered in one place
 * so the service provider can supply real ones and tests can supply fakes.
 */
final class HttpDependencies
{
    /** @var Closure(): HttpClient */
    private readonly Closure $clientFactory;

    /** @var Closure(string): ?string */
    public readonly Closure $env;

    /**
     * @param  (Closure(): HttpClient)|null  $clientFactory  A new client per destination, so each keeps its own connection.
     * @param  (Closure(int): void)|null  $sleep  Retry wait in milliseconds.
     * @param  (Closure(string): ?string)|null  $env  Reads environment variables, used for Azure managed identity.
     */
    public function __construct(
        public readonly StateStore $state,
        public readonly HostPolicy $hosts = new HostPolicy,
        ?Closure $clientFactory = null,
        public readonly ?Closure $sleep = null,
        ?Closure $env = null,
    ) {
        $this->clientFactory = $clientFactory ?? static fn (): HttpClient => new CurlHttpClient;
        $this->env = $env ?? static function (string $name): ?string {
            $value = getenv($name);

            return is_string($value) && $value !== '' ? $value : null;
        };
    }

    public function newClient(): HttpClient
    {
        return ($this->clientFactory)();
    }

    /**
     * A sender for one destination, with its own circuit breaker unless
     * $withBreaker is false (used for token requests).
     */
    public function sender(string $destination, HttpOptions $options, HttpClient $client, bool $withBreaker = true): HttpSender
    {
        $breaker = $withBreaker
            ? new CircuitBreaker($this->state, 'circuit:'.$destination, $options->circuitThreshold, $options->circuitCooldown)
            : null;

        return new HttpSender($client, $options->retry, $breaker, $destination, $this->sleep);
    }
}
