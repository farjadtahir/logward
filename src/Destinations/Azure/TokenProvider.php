<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use Logward\Contracts\StateStore;
use Logward\Exceptions\DestinationException;

/**
 * Hands out a valid access token, fetching a new one only when needed.
 *
 * The token is kept in memory and in the shared StateStore, so under
 * PHP-FPM all workers reuse one token instead of each asking Entra ID
 * for a new one on every request. Tokens are renewed five minutes before
 * they expire.
 */
final class TokenProvider
{
    private const RENEW_MARGIN_SECONDS = 300;

    private ?AccessToken $token = null;

    public function __construct(
        private readonly TokenCredential $credential,
        private readonly StateStore $store,
        private readonly string $cacheKey,
    ) {}

    /**
     * @throws DestinationException
     */
    public function token(): string
    {
        $now = time();

        if ($this->token !== null && $this->token->isValid($now, self::RENEW_MARGIN_SECONDS)) {
            return $this->token->token;
        }

        $cached = $this->fromStore();

        if ($cached !== null && $cached->isValid($now, self::RENEW_MARGIN_SECONDS)) {
            return ($this->token = $cached)->token;
        }

        $this->token = $this->credential->fetch();

        $ttl = $this->token->expiresAt - $now - self::RENEW_MARGIN_SECONDS;

        if ($ttl > 0) {
            $this->store->put($this->cacheKey, (string) json_encode(['t' => $this->token->token, 'e' => $this->token->expiresAt]), $ttl);
        }

        return $this->token->token;
    }

    /**
     * Drop the current token, for example after a 401.
     */
    public function invalidate(): void
    {
        $this->token = null;
        $this->store->forget($this->cacheKey);
    }

    private function fromStore(): ?AccessToken
    {
        $data = json_decode($this->store->get($this->cacheKey) ?? '', true);

        if (! is_array($data) || ! is_string($data['t'] ?? null) || ! is_int($data['e'] ?? null)) {
            return null;
        }

        return new AccessToken($data['t'], $data['e']);
    }
}
