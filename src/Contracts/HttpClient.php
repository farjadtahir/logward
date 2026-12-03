<?php

declare(strict_types=1);

namespace Logward\Contracts;

use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;
use Logward\Transport\TransportException;

/**
 * Sends one HTTP request. Retries, backoff and the circuit breaker live in
 * HttpSender, so implementations stay small and easy to fake in tests.
 */
interface HttpClient
{
    /**
     * Any status code is returned as a response; only network level
     * problems (DNS, TLS, timeout, refused connection) throw.
     *
     * @throws TransportException
     */
    public function send(HttpRequest $request): HttpResponse;

    /**
     * Release connections. Must be safe to call more than once.
     */
    public function close(): void;
}
