<?php

declare(strict_types=1);

namespace Logward\Benchmarks\Support;

use Logward\Contracts\HttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * Answers every request with 202 without touching the network, so delivery
 * benchmarks measure encoding and compression only.
 */
final class NullHttpClient implements HttpClient
{
    public function send(HttpRequest $request): HttpResponse
    {
        return new HttpResponse(202);
    }

    public function close(): void {}
}
