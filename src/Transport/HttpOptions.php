<?php

declare(strict_types=1);

namespace Logward\Transport;

use Logward\Support\ConfigReader;

/**
 * Settings shared by every HTTP based destination.
 */
final class HttpOptions
{
    public function __construct(
        public readonly float $timeout = 5.0,
        public readonly float $connectTimeout = 2.0,
        public readonly RetryPolicy $retry = new RetryPolicy,
        public readonly int $circuitThreshold = 5,
        public readonly int $circuitCooldown = 30,
        public readonly bool $compress = true,
        public readonly int $compressionLevel = 6,
    ) {}

    /**
     * Reads timeout, connect_timeout, compress, compression_level and the
     * retry and circuit sections of a destination's config.
     */
    public static function fromConfig(ConfigReader $config, bool $compressByDefault): self
    {
        $retry = $config->section('retry');
        $circuit = $config->section('circuit');

        return new self(
            timeout: $config->float('timeout', 5.0, 0.1),
            connectTimeout: $config->float('connect_timeout', 2.0, 0.1),
            retry: new RetryPolicy(
                maxAttempts: $retry->int('attempts', 3, 1, 10),
                baseDelayMs: $retry->int('base_delay_ms', 200, 0),
                maxDelayMs: $retry->int('max_delay_ms', 2000, 0),
            ),
            circuitThreshold: $circuit->int('threshold', 5, 1),
            circuitCooldown: $circuit->int('cooldown', 30, 1),
            compress: $config->bool('compress', $compressByDefault),
            compressionLevel: $config->int('compression_level', 6, 1, 9),
        );
    }
}
