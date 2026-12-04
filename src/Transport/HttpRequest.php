<?php

declare(strict_types=1);

namespace Logward\Transport;

/**
 * One outgoing HTTP request.
 */
final class HttpRequest
{
    /**
     * @param  array<string, string>  $headers
     * @param  float  $timeout  Seconds for the whole request.
     * @param  float  $connectTimeout  Seconds to establish the connection.
     * @param  bool  $bypassProxy  Ignore proxy environment variables, for link local endpoints such as Azure IMDS.
     * @param  string|null  $caFile  CA bundle that signs the server's certificate, for private certificate authorities.
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly float $timeout = 5.0,
        public readonly float $connectTimeout = 2.0,
        public readonly bool $bypassProxy = false,
        public readonly ?string $caFile = null,
    ) {}
}
