<?php

declare(strict_types=1);

namespace Logward\Correlation;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Global middleware, added by the service provider when correlation is on.
 * It runs first, so every log line of the request carries the request id.
 * A failure here is ignored: correlation must never break a request.
 */
final class CorrelateRequests
{
    public function __construct(private readonly RequestCorrelator $correlator) {}

    /**
     * @param  Closure(Request): mixed  $next
     */
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            $requestId = $this->correlator->begin($request);
        } catch (Throwable) {
            $requestId = null;
        }

        $response = $next($request);

        if ($requestId !== null && $response instanceof Response) {
            $this->correlator->tagResponse($response, $requestId);
        }

        return $response;
    }
}
