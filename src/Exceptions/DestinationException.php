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
 *
 * isRejected() means the service refused the payload itself (400, 413, 422
 * or a line too large to ever send). Retrying cannot help, so spooled and
 * queued batches move such lines aside instead of retrying them forever.
 *
 * When only part of a batch failed, failedLines() lists exactly those lines,
 * so the fallback file receives them and nothing that was already delivered
 * is duplicated. Destinations never let this reach the host application:
 * the buffer that calls them catches it.
 */
final class DestinationException extends LogwardException
{
    /**
     * @param  int|null  $status  HTTP status, when the failure came from an HTTP response.
     * @param  list<string>|null  $failedLines  The lines that were not delivered, or null for the whole batch.
     * @param  string|null  $responseBody  The body of the failed HTTP response, for destinations that read error details from it.
     */
    public function __construct(
        string $message,
        private readonly bool $retryable = false,
        ?Throwable $previous = null,
        private readonly ?int $status = null,
        private readonly ?array $failedLines = null,
        private readonly bool $rejected = false,
        private readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function deliveryFailed(
        string $destination,
        string $reason,
        bool $retryable = false,
        ?Throwable $previous = null,
        ?int $status = null,
        bool $rejected = false,
        ?string $responseBody = null,
    ): self {
        return new self(
            sprintf('Logward destination "%s" failed: %s', $destination, $reason),
            $retryable,
            $previous,
            $status,
            null,
            $rejected,
            $responseBody,
        );
    }

    /**
     * Some lines were delivered and these were not.
     *
     * @param  list<string>  $failedLines
     */
    public static function partial(string $destination, array $failedLines, self $cause): self
    {
        // A partial failure wrapped again on its way up keeps one prefix, not two.
        $reason = $cause->failedLines() !== null && $cause->getPrevious() instanceof self
            ? $cause->getPrevious()->getMessage()
            : $cause->getMessage();

        return new self(
            sprintf('Logward destination "%s" delivered part of a batch; %d line(s) failed: %s', $destination, count($failedLines), $reason),
            $cause->isRetryable(),
            $cause,
            $cause->status(),
            $failedLines,
            $cause->isRejected(),
        );
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function isRejected(): bool
    {
        return $this->rejected;
    }

    public function status(): ?int
    {
        return $this->status;
    }

    public function responseBody(): ?string
    {
        return $this->responseBody;
    }

    /**
     * @return list<string>|null
     */
    public function failedLines(): ?array
    {
        return $this->failedLines;
    }
}
