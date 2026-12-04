<?php

declare(strict_types=1);

namespace Logward\Correlation;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts request correlation fields into Laravel's Context.
 *
 * Laravel adds Context to the "extra" of every log record and carries it
 * into queued jobs, so a job's logs share the request id of the request
 * that dispatched it. Fields already present in Context are never
 * replaced, so an application can set its own request id first.
 */
final class RequestCorrelator
{
    /**
     * Characters allowed in an incoming request id: enough for UUIDs, ULIDs
     * and the ids proxies and load balancers send, but nothing that could
     * break a log line or carry personal data such as an email address.
     */
    private const REQUEST_ID = '/^[A-Za-z0-9._:\-]{1,128}$/';

    /** Hex characters kept from the user HMAC: 64 bits. */
    private const USER_HASH_LENGTH = 16;

    private int|string|null $lastUserId = null;

    private int|string|null $lastUserValue = null;

    public function __construct(private readonly CorrelationSettings $settings) {}

    public function settings(): CorrelationSettings
    {
        return $this->settings;
    }

    /**
     * Adds the request id and trace ids for a new request.
     *
     * @return string The request id now in Context.
     */
    public function begin(Request $request): string
    {
        $context = $this->context();
        $existing = $context->get('request_id');

        if (is_string($existing) && $existing !== '') {
            $requestId = $existing;
        } else {
            $requestId = $this->incomingRequestId($request) ?? (string) Str::uuid7();
            $context->add('request_id', $requestId);
        }

        if ($this->settings->trace) {
            foreach (TraceContext::resolve($request->headers->get('traceparent')) ?? [] as $field => $value) {
                $context->addIf($field, $value);
            }
        }

        return $requestId;
    }

    /**
     * Echoes the request id on the response unless the app already set it.
     */
    public function tagResponse(Response $response, string $requestId): void
    {
        if ($this->settings->responseHeader && ! $response->headers->has($this->settings->header)) {
            $response->headers->set($this->settings->header, $requestId);
        }
    }

    /**
     * Records the matched route: its name, or the method and URI pattern
     * ("GET orders/{order}") for unnamed routes. Patterns rather than real
     * paths, so ids in the URL never end up in this field.
     */
    public function routeMatched(Route $route, Request $request): void
    {
        if (! $this->settings->route) {
            return;
        }

        $name = $route->getName();

        $this->context()->add('route', is_string($name) && $name !== ''
            ? $name
            : $request->getMethod().' '.$route->uri());
    }

    /**
     * Records the signed in user and returns the value recorded, or null
     * when users are not recorded or the identifier is not a scalar.
     */
    public function rememberUser(Authenticatable $user): int|string|null
    {
        $field = $this->settings->userField();
        $value = $field === null ? null : $this->userValue($user->getAuthIdentifier());

        if ($field !== null && $value !== null) {
            $this->context()->add($field, $value);
        }

        return $value;
    }

    private function userValue(mixed $id): int|string|null
    {
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        // Most records in a request belong to the same user.
        if ($id === $this->lastUserId) {
            return $this->lastUserValue;
        }

        $value = $this->settings->user === 'hash'
            ? substr(hash_hmac('sha256', 'logward-user:'.$id, (string) $this->settings->userHashKey), 0, self::USER_HASH_LENGTH)
            : $id;

        $this->lastUserId = $id;

        return $this->lastUserValue = $value;
    }

    private function incomingRequestId(Request $request): ?string
    {
        if (! $this->settings->trustHeader) {
            return null;
        }

        $value = $request->headers->get($this->settings->header);

        return is_string($value) && preg_match(self::REQUEST_ID, $value) === 1 ? $value : null;
    }

    /**
     * Context is scoped to a request or job, so it is looked up each time,
     * from the current container rather than a kept one: under Octane each
     * request runs in its own copy of the container.
     */
    private function context(): Context
    {
        /** @var Context */
        return Container::getInstance()->make(Context::class);
    }
}
