<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use Logward\Exceptions\DestinationException;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpSender;
use SensitiveParameter;

/**
 * App registration (service principal) with a client secret, using the
 * OAuth 2.0 client credentials flow against Microsoft Entra ID.
 */
final class ClientSecretCredential implements TokenCredential
{
    /**
     * @param  string  $authorityHost  For example https://login.microsoftonline.com.
     * @param  string  $audience  For example https://monitor.azure.com; "/.default" is added.
     */
    public function __construct(
        private readonly HttpSender $sender,
        private readonly HttpOptions $options,
        private readonly string $destination,
        private readonly string $authorityHost,
        private readonly string $tenantId,
        private readonly string $clientId,
        #[SensitiveParameter] private readonly string $clientSecret,
        private readonly string $audience,
    ) {}

    /**
     * Keep secrets out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['tenantId' => $this->tenantId, 'clientId' => $this->clientId, 'clientSecret' => '[hidden]'];
    }

    public function fetch(): AccessToken
    {
        $request = new HttpRequest(
            'POST',
            rtrim($this->authorityHost, '/').'/'.rawurlencode($this->tenantId).'/oauth2/v2.0/token',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            http_build_query([
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope' => rtrim($this->audience, '/').'/.default',
            ], '', '&', PHP_QUERY_RFC3986),
            $this->options->timeout,
            $this->options->connectTimeout,
        );

        try {
            return TokenParser::parse($this->sender->send($request), $this->destination, time());
        } catch (DestinationException $error) {
            throw DestinationException::deliveryFailed(
                $this->destination,
                'could not get an Azure access token: '.$error->getMessage(),
                $error->isRetryable(),
                $error,
            );
        }
    }
}
