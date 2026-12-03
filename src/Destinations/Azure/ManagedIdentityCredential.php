<?php

declare(strict_types=1);

namespace Logward\Destinations\Azure;

use Closure;
use Logward\Exceptions\DestinationException;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpSender;

/**
 * Managed identity: no secret to store.
 *
 * App Service, Functions and Container Apps expose IDENTITY_ENDPOINT and
 * IDENTITY_HEADER, which are used when present. Otherwise the Azure
 * Instance Metadata Service (IMDS) is used, as on virtual machines and
 * AKS. Set client_id to pick a user assigned identity.
 */
final class ManagedIdentityCredential implements TokenCredential
{
    private const IMDS_URL = 'http://169.254.169.254/metadata/identity/oauth2/token';

    private const IMDS_API_VERSION = '2018-02-01';

    private const APP_SERVICE_API_VERSION = '2019-08-01';

    /**
     * @param  Closure(string): ?string  $env
     */
    public function __construct(
        private readonly HttpSender $sender,
        private readonly HttpOptions $options,
        private readonly string $destination,
        private readonly string $audience,
        private readonly ?string $clientId,
        private readonly Closure $env,
    ) {}

    public function fetch(): AccessToken
    {
        $endpoint = ($this->env)('IDENTITY_ENDPOINT');
        $secretHeader = ($this->env)('IDENTITY_HEADER');

        $request = $endpoint !== null && $secretHeader !== null
            ? $this->appServiceRequest($endpoint, $secretHeader)
            : $this->imdsRequest();

        try {
            return TokenParser::parse($this->sender->send($request), $this->destination, time());
        } catch (DestinationException $error) {
            throw DestinationException::deliveryFailed(
                $this->destination,
                'could not get a managed identity token: '.$error->getMessage(),
                $error->isRetryable(),
                $error,
            );
        }
    }

    private function appServiceRequest(string $endpoint, string $secretHeader): HttpRequest
    {
        return new HttpRequest(
            'GET',
            $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$this->query(self::APP_SERVICE_API_VERSION),
            ['X-IDENTITY-HEADER' => $secretHeader],
            timeout: $this->options->timeout,
            connectTimeout: $this->options->connectTimeout,
            bypassProxy: true,
        );
    }

    private function imdsRequest(): HttpRequest
    {
        return new HttpRequest(
            'GET',
            self::IMDS_URL.'?'.$this->query(self::IMDS_API_VERSION),
            // Required by IMDS, which also must not be reached through a proxy.
            ['Metadata' => 'true'],
            timeout: $this->options->timeout,
            connectTimeout: $this->options->connectTimeout,
            bypassProxy: true,
        );
    }

    private function query(string $apiVersion): string
    {
        $parameters = ['api-version' => $apiVersion, 'resource' => $this->audience];

        if ($this->clientId !== null) {
            $parameters['client_id'] = $this->clientId;
        }

        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
