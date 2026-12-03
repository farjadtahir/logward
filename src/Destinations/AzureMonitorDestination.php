<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Destinations\Azure\ClientSecretCredential;
use Logward\Destinations\Azure\ManagedIdentityCredential;
use Logward\Destinations\Azure\TokenProvider;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Support\ConfigReader;
use Logward\Transport\HttpDependencies;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpSender;

/**
 * Sends logs to Azure Monitor Logs through the Logs Ingestion API.
 *
 * Records are posted as they are, a JSON array of Logward's JSON lines, to
 *
 *     {endpoint}/dataCollectionRules/{rule_id}/streams/{stream}?api-version=2023-01-01
 *
 * so the Data Collection Rule's stream declares Logward's fields
 * (timestamp, level, channel, message, context, extra) and its transform
 * maps them to table columns. The README has a ready to use DCR. Sending
 * the lines unchanged means no record is decoded or re-encoded here.
 *
 * Limits respected: 1 MB per call (compressed or not, so the uncompressed
 * size is kept under it), with gzip used to save bandwidth. A 401 drops
 * the cached token and tries once more with a fresh one.
 */
final class AzureMonitorDestination extends AbstractHttpDestination
{
    private const API_VERSION = '2023-01-01';

    /** The service limit is 1 MB per call; stay a little under it. */
    private const MAX_CALL_BYTES = 1_000_000;

    private const MAX_RECORDS = 10_000;

    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        private readonly TokenProvider $tokens,
    ) {
        parent::__construct($name, $sender, $options);
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(string $name, array $config, HttpDependencies $dependencies): self
    {
        $reader = new ConfigReader($config, "destinations.{$name}");
        $reader->onlyKeys([...DestinationRegistry::COMMON_KEYS, ...HttpOptions::KEYS, 'endpoint', 'rule_id', 'stream', 'auth', 'tenant_id', 'client_id', 'client_secret', 'authority_host', 'audience']);
        $options = HttpOptions::fromConfig($reader, compressByDefault: true);

        $endpoint = rtrim($reader->string('endpoint'), '/');
        $dependencies->hosts->assertAllowed($endpoint, $reader->path('endpoint'));

        $ruleId = $reader->string('rule_id');
        $stream = $reader->string('stream');

        foreach (['rule_id' => $ruleId, 'stream' => $stream] as $key => $value) {
            if (preg_match('/^[A-Za-z0-9_\-]+$/', $value) !== 1) {
                throw ConfigurationException::invalidValue($reader->path($key), 'letters, digits, dash or underscore', $value);
            }
        }

        $audience = $reader->string('audience', 'https://monitor.azure.com');
        $client = $dependencies->newClient();

        // Token requests get retries but no circuit breaker of their own;
        // the ingestion requests' breaker already covers an outage.
        $tokenSender = $dependencies->sender($name, $options, $client, withBreaker: false);

        $credential = match ($reader->string('auth', 'client_secret')) {
            'client_secret' => self::clientSecretCredential($reader, $name, $options, $tokenSender, $audience, $dependencies),
            'managed_identity' => new ManagedIdentityCredential(
                $tokenSender,
                $options,
                $name,
                $audience,
                $reader->nullableString('client_id'),
                $dependencies->env,
            ),
            default => throw ConfigurationException::invalidValue($reader->path('auth'), 'client_secret or managed_identity', $config['auth'] ?? null),
        };

        $tokens = new TokenProvider(
            $credential,
            $dependencies->state,
            'azure-token:'.hash('sha256', $endpoint.'|'.$audience.'|'.serialize([$config['tenant_id'] ?? null, $config['client_id'] ?? null])),
        );

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            sprintf('%s/dataCollectionRules/%s/streams/%s?api-version=%s', $endpoint, $ruleId, $stream, self::API_VERSION),
            $tokens,
        );
    }

    /**
     * Keep tokens and credentials out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'url' => $this->url];
    }

    protected function maxBatchBytes(): int
    {
        return self::MAX_CALL_BYTES;
    }

    protected function maxBatchRecords(): int
    {
        return self::MAX_RECORDS;
    }

    protected function deliver(array $lines): void
    {
        $body = $this->jsonArray($lines);

        try {
            $this->post($body);
        } catch (DestinationException $error) {
            if ($error->status() !== 401) {
                throw $error;
            }

            // The token may have been revoked or rotated early; try once with a new one.
            $this->tokens->invalidate();
            $this->post($body);
        }
    }

    private function post(string $body): void
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->tokens->token(),
            'Content-Type' => 'application/json',
            'x-ms-client-request-id' => self::requestId(),
        ];

        $body = $this->compress($body, $headers);

        $this->sender->send(new HttpRequest('POST', $this->url, $headers, $body, $this->options->timeout, $this->options->connectTimeout));
    }

    private static function clientSecretCredential(
        ConfigReader $reader,
        string $name,
        HttpOptions $options,
        HttpSender $sender,
        string $audience,
        HttpDependencies $dependencies,
    ): ClientSecretCredential {
        $authority = rtrim($reader->string('authority_host', 'https://login.microsoftonline.com'), '/');
        $dependencies->hosts->assertAllowed($authority, $reader->path('authority_host'));

        return new ClientSecretCredential(
            $sender,
            $options,
            $name,
            $authority,
            $reader->string('tenant_id'),
            $reader->string('client_id'),
            $reader->string('client_secret'),
            $audience,
        );
    }

    /**
     * A random version 4 UUID, which Azure support can use to trace a request.
     */
    private static function requestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
