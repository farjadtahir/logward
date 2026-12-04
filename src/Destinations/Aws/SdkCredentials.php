<?php

declare(strict_types=1);

namespace Logward\Destinations\Aws;

use Closure;
use Logward\Exceptions\DestinationException;
use RuntimeException;
use Throwable;

/**
 * Credentials from the AWS SDK for PHP's default chain: environment
 * variables, the shared config and credentials files (profiles and SSO),
 * web identity tokens (EKS), ECS task roles and EC2 instance roles.
 *
 * The SDK is optional, so it is reached only through runtime checks.
 * Credentials are kept until five minutes before they expire.
 */
final class SdkCredentials implements CredentialSource
{
    private const PROVIDER_CLASS = 'Aws\Credentials\CredentialProvider';

    /** Seconds before expiry when credentials are fetched again. */
    private const REFRESH_MARGIN = 300;

    /** @var (Closure(): mixed)|null The SDK's credential provider; calling it returns a promise of credentials. */
    private ?Closure $provider = null;

    private ?AwsCredentials $current = null;

    public function __construct(private readonly string $destination) {}

    public static function available(): bool
    {
        return class_exists(self::PROVIDER_CLASS);
    }

    public function credentials(bool $refresh = false): AwsCredentials
    {
        if (! $refresh && $this->current !== null && ! $this->current->expiresWithin(self::REFRESH_MARGIN)) {
            return $this->current;
        }

        try {
            if ($refresh || $this->provider === null) {
                $this->provider = self::newProvider();
            }

            return $this->current = self::convert(($this->provider)());
        } catch (Throwable $error) {
            throw DestinationException::deliveryFailed(
                $this->destination,
                'could not get AWS credentials from the SDK: '.$error->getMessage(),
                retryable: true,
                previous: $error,
            );
        }
    }

    /**
     * @return Closure(): mixed
     */
    private static function newProvider(): Closure
    {
        $factory = [self::PROVIDER_CLASS, 'defaultProvider'];

        if (! is_callable($factory)) {
            throw new RuntimeException('the AWS SDK for PHP is not installed');
        }

        $provider = $factory();

        if (! is_callable($provider)) {
            throw new RuntimeException('the AWS SDK returned no credential provider');
        }

        return Closure::fromCallable($provider);
    }

    /**
     * Turns the SDK's promise of credentials into AwsCredentials.
     */
    private static function convert(mixed $promise): AwsCredentials
    {
        $credentials = is_object($promise) && method_exists($promise, 'wait') ? $promise->wait() : null;

        if (! is_object($credentials)
            || ! method_exists($credentials, 'getAccessKeyId')
            || ! method_exists($credentials, 'getSecretKey')
            || ! method_exists($credentials, 'getSecurityToken')
            || ! method_exists($credentials, 'getExpiration')) {
            throw new RuntimeException('the AWS SDK returned no usable credentials');
        }

        $key = $credentials->getAccessKeyId();
        $secret = $credentials->getSecretKey();
        $token = $credentials->getSecurityToken();
        $expires = $credentials->getExpiration();

        if (! is_string($key) || $key === '' || ! is_string($secret) || $secret === '') {
            throw new RuntimeException('the AWS SDK returned empty credentials');
        }

        return new AwsCredentials(
            $key,
            $secret,
            is_string($token) && $token !== '' ? $token : null,
            is_int($expires) ? $expires : null,
        );
    }
}
