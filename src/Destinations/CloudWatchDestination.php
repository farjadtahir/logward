<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Destinations\Aws\AwsCredentials;
use Logward\Destinations\Aws\CredentialSource;
use Logward\Destinations\Aws\SdkCredentials;
use Logward\Destinations\Aws\SignatureV4;
use Logward\Destinations\Aws\StaticCredentials;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Support\ConfigReader;
use Logward\Transport\HttpDependencies;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpResponse;
use Logward\Transport\HttpSender;

/**
 * Sends logs to Amazon CloudWatch Logs with PutLogEvents.
 *
 * Each line becomes one log event: the JSON record as the message, with
 * its own time. CloudWatch wants each batch in time order and spanning at
 * most 24 hours, so events are sorted and split by time before sending.
 *
 * Requests are signed with Signature Version 4. Credentials come from
 * config (access key, secret and optional session token) or, when none are
 * set, from the AWS SDK's default chain (roles on EC2, ECS and EKS,
 * profiles, SSO), if the SDK is installed.
 *
 * CloudWatch answers most errors with HTTP 400, so the error type in the
 * body decides what happens: throttling is retried later, a missing log
 * stream is created (and the log group too, when allowed), expired
 * credentials are fetched again, and only an invalid request is treated as
 * refused. Events CloudWatch skips for being too old or too new are
 * reported as refused while the rest of the batch is kept.
 */
final class CloudWatchDestination extends AbstractHttpDestination
{
    private const TARGET_PREFIX = 'Logs_20140328.';

    /** PutLogEvents counts each event's message plus 26 bytes against 1 MiB. */
    private const MAX_BATCH_BYTES = 1_048_576;

    private const EVENT_OVERHEAD = 26;

    private const MAX_EVENTS = 10_000;

    private const MAX_SPAN_MS = 86_400_000;

    /** The timestamp every formatted record starts with. */
    private const RECORD_START = '/^\{"timestamp":"(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):(\d\d)\.(\d{3})([+-])(\d\d):(\d\d)"/';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    private const RETRYABLE_ERRORS = ['ThrottlingException', 'ServiceUnavailableException', 'LimitExceededException', 'RequestTimeout', 'RequestTimeoutException'];

    private const CREDENTIAL_ERRORS = ['ExpiredTokenException', 'ExpiredToken', 'RequestExpired'];

    private const REFUSED_ERRORS = ['InvalidParameterException', 'SerializationException', 'ValidationException'];

    public function __construct(
        string $name,
        HttpSender $sender,
        HttpOptions $options,
        private readonly string $url,
        private readonly SignatureV4 $signer,
        private readonly CredentialSource $credentials,
        private readonly string $group,
        private readonly string $streamTemplate,
        private readonly bool $createStream,
        private readonly bool $createGroup,
        private readonly int $maxRecords,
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
        $reader->onlyKeys([
            ...DestinationRegistry::COMMON_KEYS, ...HttpOptions::KEYS,
            'region', 'group', 'stream', 'create_stream', 'create_group', 'key', 'secret', 'token', 'endpoint',
            'max_batch_records',
        ]);
        $options = HttpOptions::fromConfig($reader, compressByDefault: false);

        $region = $reader->string('region');

        if (preg_match('/^[a-z]{2}(-[a-z]+)+-\d+$/', $region) !== 1) {
            throw ConfigurationException::invalidValue($reader->path('region'), 'an AWS region such as eu-west-1', $region);
        }

        $group = $reader->string('group');

        if (preg_match('/^[.\-_\/#A-Za-z0-9]{1,512}$/', $group) !== 1) {
            throw ConfigurationException::invalidValue($reader->path('group'), 'a log group name (letters, digits and . _ - / #)', $group);
        }

        $stream = $reader->string('stream', '{host}');

        if (str_contains($stream, ':') || str_contains($stream, '*') || strlen($stream) > 512) {
            throw ConfigurationException::invalidValue($reader->path('stream'), 'a log stream name without : or *', $stream);
        }

        $url = rtrim($reader->nullableString('endpoint') ?? "https://logs.{$region}.amazonaws.com", '/').'/';
        $dependencies->hosts->assertAllowed($url, $reader->path($reader->nullableString('endpoint') === null ? 'region' : 'endpoint'));

        $client = $dependencies->newClient();

        return new self(
            $name,
            $dependencies->sender($name, $options, $client),
            $options,
            $url,
            new SignatureV4('logs', $region),
            self::credentialSource($reader, $name),
            $group,
            $stream,
            $reader->bool('create_stream', true),
            $reader->bool('create_group', false),
            $reader->int('max_batch_records', self::MAX_EVENTS, 1, self::MAX_EVENTS),
        );
    }

    /**
     * Keep secrets out of var_dump and print_r output.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['name' => $this->name, 'url' => $this->url, 'group' => $this->group, 'stream' => $this->streamTemplate, 'credentials' => '[hidden]'];
    }

    /**
     * The stream name for now, with {host} and {date} filled in.
     */
    public function streamName(): string
    {
        $host = (string) preg_replace('/[:*]/', '_', gethostname() ?: 'unknown');

        return str_replace(['{host}', '{date}'], [$host, gmdate('Y-m-d')], $this->streamTemplate);
    }

    protected function maxBatchBytes(): int
    {
        return self::MAX_BATCH_BYTES;
    }

    protected function maxBatchRecords(): int
    {
        return $this->maxRecords;
    }

    protected function perLineOverhead(): int
    {
        return self::EVENT_OVERHEAD;
    }

    protected function fixedOverhead(): int
    {
        return 0;
    }

    protected function deliver(array $lines): void
    {
        $refused = [];
        $stream = $this->streamName();
        $batches = self::batches($lines);

        foreach ($batches as $index => $batch) {
            try {
                $refused = [...$refused, ...$this->putEvents($stream, $batch)];
            } catch (DestinationException $error) {
                $unsent = [];

                foreach (array_slice($batches, $index) as $remaining) {
                    array_push($unsent, ...array_column($remaining, 'line'));
                }

                $failed = [...$refused, ...$unsent];

                if (count($failed) === count($lines)) {
                    throw $error;
                }

                throw DestinationException::partial($this->name, $failed, $error);
            }
        }

        if ($refused !== []) {
            throw DestinationException::partial($this->name, $refused, DestinationException::deliveryFailed(
                $this->name,
                sprintf('CloudWatch skipped %d event(s) as too old or too new', count($refused)),
                rejected: true,
            ));
        }
    }

    /**
     * The lines as events, sorted by time and split so that no batch spans
     * more than 24 hours.
     *
     * @param  list<string>  $lines
     * @return list<list<array{timestamp: int, message: string, line: string}>>
     */
    public static function batches(array $lines): array
    {
        $events = [];
        $order = [];
        $now = null;

        foreach ($lines as $position => $line) {
            $message = rtrim($line, "\n");
            $timestamp = self::timestamp($message) ?? ($now ??= (int) floor(microtime(true) * 1000));
            $events[$position] = ['timestamp' => $timestamp, 'message' => $message, 'line' => $line];
            $order[$position] = $timestamp;
        }

        // asort keeps equal times in their original order (sorting is stable since PHP 8).
        asort($order);

        $batches = [];
        $current = [];

        foreach (array_keys($order) as $position) {
            $event = $events[$position];

            if ($current !== [] && $event['timestamp'] - $current[0]['timestamp'] > self::MAX_SPAN_MS) {
                $batches[] = $current;
                $current = [];
            }

            $current[] = $event;
        }

        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * Sends one batch, creating the stream (and group) once if missing.
     *
     * @param  list<array{timestamp: int, message: string, line: string}>  $events
     * @return list<string> Lines CloudWatch skipped as too old, expired or too new.
     *
     * @throws DestinationException
     */
    private function putEvents(string $stream, array $events): array
    {
        $body = (string) json_encode([
            'logGroupName' => $this->group,
            'logStreamName' => $stream,
            'logEvents' => array_map(static fn (array $event): array => ['timestamp' => $event['timestamp'], 'message' => $event['message']], $events),
        ], self::JSON_FLAGS);

        try {
            $response = $this->call('PutLogEvents', $body);
        } catch (DestinationException $error) {
            if (self::errorType($error) !== 'ResourceNotFoundException' || ! $this->createStream) {
                throw $error;
            }

            $this->createStream($stream, $error);
            $response = $this->call('PutLogEvents', $body);
        }

        return self::skipped($response, $events);
    }

    /**
     * Creates the log stream, and the log group first when it is missing
     * and allowed. "Already exists" counts as success: another worker
     * may have created it at the same moment.
     *
     * @throws DestinationException
     */
    private function createStream(string $stream, DestinationException $notFound): void
    {
        if ($this->createGroup && str_contains(strtolower($notFound->responseBody() ?? ''), 'log group')) {
            $this->createIgnoringExisting('CreateLogGroup', ['logGroupName' => $this->group]);
        }

        $this->createIgnoringExisting('CreateLogStream', ['logGroupName' => $this->group, 'logStreamName' => $stream]);
    }

    /**
     * @param  array<string, string>  $payload
     *
     * @throws DestinationException
     */
    private function createIgnoringExisting(string $action, array $payload): void
    {
        try {
            $this->call($action, (string) json_encode($payload, self::JSON_FLAGS));
        } catch (DestinationException $error) {
            if (self::errorType($error) !== 'ResourceAlreadyExistsException') {
                throw $error;
            }
        }
    }

    /**
     * One signed call to the CloudWatch Logs API. Errors are reclassified
     * by their AWS error type; expired credentials are fetched again once.
     *
     * @throws DestinationException
     */
    private function call(string $action, string $body, bool $retriedCredentials = false): HttpResponse
    {
        $headers = $this->signer->sign('POST', $this->url, [
            'Content-Type' => 'application/x-amz-json-1.1',
            'X-Amz-Target' => self::TARGET_PREFIX.$action,
        ], $body, $this->credentials->credentials($retriedCredentials));

        try {
            return $this->postBody($this->url, $headers, $body);
        } catch (DestinationException $error) {
            $type = self::errorType($error);

            if ($type !== null && in_array($type, self::CREDENTIAL_ERRORS, true) && ! $retriedCredentials) {
                return $this->call($action, $body, true);
            }

            throw $this->classify($error, $type, $action);
        }
    }

    /**
     * The same failure, with retryable and refused set from the AWS error
     * type rather than the HTTP status: CloudWatch uses 400 for throttling
     * and bad credentials as well as for invalid requests.
     */
    private function classify(DestinationException $error, ?string $type, string $action): DestinationException
    {
        if ($type === null || $error->status() !== 400) {
            return $error;
        }

        return DestinationException::deliveryFailed(
            $this->name,
            sprintf('%s failed with %s: %s', $action, $type, self::errorMessage($error)),
            retryable: in_array($type, self::RETRYABLE_ERRORS, true),
            previous: $error,
            status: 400,
            rejected: in_array($type, self::REFUSED_ERRORS, true),
            responseBody: $error->responseBody(),
        );
    }

    /**
     * @param  list<array{timestamp: int, message: string, line: string}>  $events
     * @return list<string>
     */
    private static function skipped(HttpResponse $response, array $events): array
    {
        if (! str_contains($response->body, 'rejectedLogEventsInfo')) {
            return [];
        }

        $decoded = json_decode($response->body, true);
        $info = is_array($decoded) ? ($decoded['rejectedLogEventsInfo'] ?? null) : null;

        if (! is_array($info)) {
            return [];
        }

        // End indexes are exclusive and the start index inclusive, as AWS documents them.
        $tooOld = max(is_int($info['tooOldLogEventEndIndex'] ?? null) ? $info['tooOldLogEventEndIndex'] : 0, is_int($info['expiredLogEventEndIndex'] ?? null) ? $info['expiredLogEventEndIndex'] : 0);
        $tooNew = is_int($info['tooNewLogEventStartIndex'] ?? null) ? $info['tooNewLogEventStartIndex'] : count($events);

        $skipped = [];

        foreach ($events as $index => $event) {
            if ($index < $tooOld || $index >= $tooNew) {
                $skipped[] = $event['line'];
            }
        }

        return $skipped;
    }

    private static function errorType(DestinationException $error): ?string
    {
        $decoded = json_decode($error->responseBody() ?? '', true);
        $type = is_array($decoded) ? ($decoded['__type'] ?? null) : null;

        if (! is_string($type) || $type === '') {
            return null;
        }

        // "com.amazonaws.logs#ThrottlingException" names the same type.
        $hash = strrpos($type, '#');

        return $hash === false ? $type : substr($type, $hash + 1);
    }

    private static function errorMessage(DestinationException $error): string
    {
        $decoded = json_decode($error->responseBody() ?? '', true);
        $message = is_array($decoded) ? ($decoded['message'] ?? $decoded['Message'] ?? null) : null;

        return is_string($message) ? $message : 'no message';
    }

    /**
     * Milliseconds since the epoch from the timestamp a record starts
     * with, or null for a line without one.
     */
    private static function timestamp(string $line): ?int
    {
        if (preg_match(self::RECORD_START, $line, $match) !== 1) {
            return null;
        }

        $seconds = (int) gmmktime((int) $match[4], (int) $match[5], (int) $match[6], (int) $match[2], (int) $match[3], (int) $match[1]);
        $offset = ((int) $match[9] * 3600 + (int) $match[10] * 60) * ($match[8] === '-' ? -1 : 1);

        return ($seconds - $offset) * 1000 + (int) $match[7];
    }

    /**
     * @throws ConfigurationException
     */
    private static function credentialSource(ConfigReader $reader, string $name): CredentialSource
    {
        $key = $reader->nullableString('key');
        $secret = $reader->nullableString('secret');

        if ($key !== null) {
            if ($secret === null) {
                throw ConfigurationException::invalidValue($reader->path('secret'), 'the secret access key that goes with key', null);
            }

            return new StaticCredentials(new AwsCredentials($key, $secret, $reader->nullableString('token')));
        }

        if (! SdkCredentials::available()) {
            throw new ConfigurationException(sprintf(
                'Logward destinations.%s needs AWS credentials: set key and secret (AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY), or install aws/aws-sdk-php to use roles, profiles and the rest of the default credential chain.',
                $name,
            ));
        }

        return new SdkCredentials($name);
    }
}
