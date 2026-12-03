<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use SensitiveParameter;

/**
 * A bearer token and when it stops working.
 */
final class AccessToken
{
    public function __construct(
        #[SensitiveParameter] public readonly string $token,
        public readonly int $expiresAt,
    ) {}

    /**
     * Usable for at least $marginSeconds more.
     */
    public function isValid(int $now, int $marginSeconds): bool
    {
        return $this->expiresAt - $marginSeconds > $now;
    }

    /**
     * Keep the token out of debug output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['expiresAt' => $this->expiresAt];
    }
}
