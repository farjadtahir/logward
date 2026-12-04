<?php

declare(strict_types=1);

namespace Logward\Destinations\Aws;

/**
 * Credentials given in config, such as AWS_ACCESS_KEY_ID and
 * AWS_SECRET_ACCESS_KEY (and AWS_SESSION_TOKEN for temporary keys).
 */
final class StaticCredentials implements CredentialSource
{
    public function __construct(private readonly AwsCredentials $credentials) {}

    public function credentials(bool $refresh = false): AwsCredentials
    {
        return $this->credentials;
    }
}
