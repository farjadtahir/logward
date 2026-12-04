<?php

declare(strict_types=1);

namespace Logward\Config;

use Logward\Security\DestinationSecurity;
use Logward\Security\KeyRing;
use Monolog\Level;

/**
 * Everything needed to build one Logward channel, validated and compiled once.
 *
 * Doing the validation and normalisation here, at channel creation, keeps the
 * per record path free of config lookups and type checks.
 */
final class ChannelSettings
{
    /**
     * @param  RedactionSettings|null  $redaction  Null when PII redaction is off for this channel.
     * @param  array<string, array<string, mixed>>  $destinations  Destination name to its raw config.
     * @param  array<string, DestinationSecurity>  $security  Destination name to its encryption and hash chain options.
     * @param  array<string, scalar|null>  $context  Static fields added to every record.
     * @param  list<string>  $processors  Container bindings or class names of extra processors.
     * @param  bool  $fallbackEncrypt  Write fallback lines encrypted, to "<fallback path>.enc".
     * @param  KeyRing|null  $fallbackKeys  Keys for encrypted fallback files; kept when encryption is off so older files stay readable.
     */
    public function __construct(
        public readonly string $name,
        public readonly Level $level,
        public readonly DetailProfile $profile,
        public readonly ?RedactionSettings $redaction,
        public readonly array $destinations,
        public readonly BufferSettings $buffer,
        public readonly ?string $fallbackPath,
        public readonly array $context,
        public readonly bool $includeHost,
        public readonly array $processors,
        public readonly array $security = [],
        public readonly DeliveryMode $delivery = DeliveryMode::Direct,
        public readonly ?QueueSettings $queue = null,
        public readonly GateSettings $gate = new GateSettings,
        public readonly bool $fallbackEncrypt = false,
        public readonly ?KeyRing $fallbackKeys = null,
    ) {}
}
