<?php

declare(strict_types=1);

namespace Logward\Correlation;

/**
 * Compiled form of the "correlation" section: which request details are
 * attached to every log record.
 *
 * Correlation is app wide rather than per channel, because the values live
 * in Laravel's Context and so reach every channel and every queued job.
 */
final class CorrelationSettings
{
    /**
     * Every field correlation can add. Detail profiles keep these even when
     * they drop the rest of "extra".
     */
    public const FIELDS = ['request_id', 'route', 'user_hash', 'user_id', 'trace_id', 'span_id', 'parent_span_id'];

    /**
     * Fields that only ever hold hex ids. Redaction leaves them as they are,
     * so a run of digits inside a trace id is never mistaken for a card number.
     */
    public const HEX_FIELDS = ['user_hash', 'trace_id', 'span_id', 'parent_span_id'];

    /**
     * @param  string  $header  Request header holding an incoming request id, echoed on the response.
     * @param  bool  $trustHeader  Use a valid incoming request id instead of generating one.
     * @param  'hash'|'id'|null  $user  How the signed in user is recorded; null to leave it out.
     * @param  string|null  $userHashKey  HMAC key for "hash" mode (Laravel's APP_KEY).
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly string $header = 'X-Request-Id',
        public readonly bool $trustHeader = true,
        public readonly bool $responseHeader = true,
        public readonly bool $route = true,
        public readonly ?string $user = null,
        public readonly bool $trace = true,
        public readonly ?string $userHashKey = null,
    ) {}

    /**
     * The extra key the user is recorded under, or null when it is not recorded.
     */
    public function userField(): ?string
    {
        return match ($this->user) {
            'hash' => 'user_hash',
            'id' => 'user_id',
            default => null,
        };
    }
}
