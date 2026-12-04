<?php

declare(strict_types=1);

namespace Logward\Transport;

use Closure;
use DateTimeImmutable;
use Logward\Contracts\HttpClient;
use Logward\Exceptions\DestinationException;

/**
 * Sends a request with retries, Retry-After handling and a circuit breaker.
 *
 * Retried: network failures, 408, 429 and 5xx. Not retried: other 4xx,
 * because sending the same thing again cannot fix bad credentials or a
 * malformed payload. A refused payload (400, 413, 422) is reported without
 * touching the circuit breaker, because it is about that payload, not the
 * health of the destination.
 */
final class HttpSender
{
    private const RETRYABLE_STATUSES = [408, 425, 429, 500, 502, 503, 504];

    /** The service refused the payload itself; sending it again cannot succeed. */
    private const REJECTED_STATUSES = [400, 413, 422];

    /** @var Closure(int): void */
    private readonly Closure $sleep;

    /**
     * @param  (Closure(int): void)|null  $sleep  Waits the given milliseconds; injectable for tests.
     */
    public function __construct(
        private readonly HttpClient $client,
        private readonly RetryPolicy $retry,
        private readonly ?CircuitBreaker $breaker,
        private readonly string $destination,
        ?Closure $sleep = null,
    ) {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * @throws DestinationException When the request did not succeed. status() holds the last HTTP status, if any.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        if ($this->breaker !== null && ! $this->breaker->allows()) {
            throw DestinationException::deliveryFailed(
                $this->destination,
                'circuit open after repeated failures; skipping until the cooldown ends',
                retryable: true,
            );
        }

        $attempt = 0;

        while (true) {
            $attempt++;
            $response = null;
            $networkError = null;

            try {
                $response = $this->client->send($request);
            } catch (TransportException $error) {
                $networkError = $error;
            }

            if ($response !== null && $response->successful()) {
                $this->breaker?->recordSuccess();

                return $response;
            }

            $status = $response?->status;
            $retryable = $response === null || in_array($status, self::RETRYABLE_STATUSES, true);
            $retryAfter = $response === null ? null : self::retryAfterSeconds($response);

            if ($retryable) {
                $delay = $this->retry->delayMs($attempt, $retryAfter);

                if ($delay !== null) {
                    ($this->sleep)($delay);

                    continue;
                }
            }

            if (! in_array($status, self::REJECTED_STATUSES, true)) {
                $this->breaker?->recordFailure();

                if ($retryAfter !== null && $retryAfter * 1000 > $this->retry->maxDelayMs) {
                    // The server asked for a longer pause than we can wait inline.
                    $this->breaker?->openFor($retryAfter);
                }
            }

            $reason = $response === null
                ? $networkError->getMessage()
                : sprintf('HTTP %d %s', $response->status, $response->excerpt());

            throw DestinationException::deliveryFailed(
                $this->destination,
                $reason.($attempt > 1 ? " (after {$attempt} attempts)" : ''),
                $retryable,
                $networkError,
                $status,
                in_array($status, self::REJECTED_STATUSES, true),
                $response?->body,
            );
        }
    }

    public function close(): void
    {
        $this->client->close();
    }

    /**
     * Retry-After may be seconds or an HTTP date.
     */
    public static function retryAfterSeconds(HttpResponse $response): ?float
    {
        $value = $response->header('retry-after');

        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }

        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value);

        return $date === false ? null : max(0.0, (float) ($date->getTimestamp() - time()));
    }
}
