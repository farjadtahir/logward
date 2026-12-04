<?php

declare(strict_types=1);

namespace Logward\Destinations\Aws;

use SensitiveParameter;

/**
 * One set of AWS credentials: long lived keys, or temporary ones from a
 * role, which also carry a session token and an expiry time.
 */
final class AwsCredentials
{
    /**
     * @param  int|null  $expiresAt  Unix time the credentials stop working, for temporary credentials.
     */
    public function __construct(
        public readonly string $accessKeyId,
        #[SensitiveParameter] public readonly string $secretKey,
        #[SensitiveParameter] public readonly ?string $sessionToken = null,
        public readonly ?int $expiresAt = null,
    ) {}

    /**
     * Whether the credentials expire within the given number of seconds.
     */
    public function expiresWithin(int $seconds, ?int $now = null): bool
    {
        return $this->expiresAt !== null && $this->expiresAt - ($now ?? time()) <= $seconds;
    }

    /**
     * Keep secrets out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['accessKeyId' => $this->accessKeyId, 'secretKey' => '[hidden]', 'sessionToken' => $this->sessionToken === null ? null : '[hidden]', 'expiresAt' => $this->expiresAt];
    }
}
