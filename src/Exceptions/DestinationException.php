<?php

declare(strict_types=1);

namespace Logward\Exceptions;

use Throwable;

/**
 * Raised by a destination when a batch could not be delivered.
 *
 * The retryable flag tells the transport layer whether trying again can help
 * (a timeout, a lock, a 429 or 5xx) or whether the batch should go straight
 * to the fallback (bad credentials, a 400, a path that can never be written).
 * Destinations never let this reach the host application: the buffer that
 * calls them catches it and routes the batch to the fallback writer.
 */
final class DestinationException extends LogwardException
{
    public function __construct(
        string $message,
        private readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function deliveryFailed(
        string $destination,
        string $reason,
        bool $retryable = false,
        ?Throwable $previous = null,
    ): self {
        return new self(
            sprintf('Logward destination "%s" failed: %s', $destination, $reason),
            $retryable,
            $previous,
        );
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
