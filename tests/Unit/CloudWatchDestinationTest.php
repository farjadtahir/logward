<?php

declare(strict_types=1);

use Logward\Destinations\CloudWatchDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * @param  array<string, mixed>  $overrides
 */
function cloudWatchDestination(FakeHttpClient $client, array $overrides = []): CloudWatchDestination
{
    return CloudWatchDestination::fromConfig('cloudwatch', array_replace([
        'region' => 'eu-west-1',
        'group' => '/laravel/shop',
        'stream' => 'web',
        'key' => 'AKIDEXAMPLE',
        'secret' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
        'retry' => ['attempts' => 1],
    ], $overrides), fakeHttp($client));
}

/**
 * @return array<string, mixed>
 */
function cloudWatchCall(HttpRequest $request): array
{
    return ['target' => $request->headers['X-Amz-Target']] + json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
}

function awsError(string $type, string $message = 'failed'): HttpResponse
{
    return new HttpResponse(400, [], (string) json_encode(['__type' => $type, 'message' => $message]));
}

function timedLine(string $timestamp, string $message): string
{
    return json_encode(['timestamp' => $timestamp, 'level' => 'info', 'channel' => 'test', 'message' => $message])."\n";
}

it('puts signed events with the record time', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], '{}'));

    cloudWatchDestination($client)->send([jsonLine(1)]);

    $request = $client->requests[0];
    $call = cloudWatchCall($request);

    expect($request->url)->toBe('https://logs.eu-west-1.amazonaws.com/')
        ->and($request->headers['Content-Type'])->toBe('application/x-amz-json-1.1')
        ->and($request->headers['Authorization'])->toStartWith('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/')
        ->and($request->headers['Authorization'])->toContain('/eu-west-1/logs/aws4_request')
        ->and($call)->toBe([
            'target' => 'Logs_20140328.PutLogEvents',
            'logGroupName' => '/laravel/shop',
            'logStreamName' => 'web',
            'logEvents' => [['timestamp' => 1796378400000, 'message' => rtrim(jsonLine(1))]],
        ]);
});

it('sorts events by time and splits batches longer than a day', function (): void {
    $client = (new FakeHttpClient)->always(new HttpResponse(200, [], '{}'));

    cloudWatchDestination($client)->send([
        timedLine('2026-12-04T10:00:00.000+00:00', 'second'),
        timedLine('2026-12-04T09:00:00.000+00:00', 'first'),
        timedLine('2026-12-05T11:00:00.000+00:00', 'next day'),
        timedLine('2026-12-04T10:00:00.000+00:00', 'third'),
    ]);

    $messages = array_map(
        static fn (HttpRequest $request): array => array_map(static fn (array $event): string => json_decode($event['message'], true)['message'], cloudWatchCall($request)['logEvents']),
        $client->requests,
    );

    expect($messages)->toBe([['first', 'second', 'third'], ['next day']]);
});

it('creates a missing log stream and tries again', function (): void {
    $client = (new FakeHttpClient)->push(
        awsError('ResourceNotFoundException', 'The specified log stream does not exist.'),
        new HttpResponse(200, [], '{}'),
        new HttpResponse(200, [], '{}'),
    );

    cloudWatchDestination($client, ['stream' => 'web-{date}'])->send([jsonLine(1)]);

    expect(array_column(array_map(cloudWatchCall(...), $client->requests), 'target'))->toBe([
        'Logs_20140328.PutLogEvents',
        'Logs_20140328.CreateLogStream',
        'Logs_20140328.PutLogEvents',
    ])->and(cloudWatchCall($client->requests[1])['logStreamName'])->toBe('web-'.gmdate('Y-m-d'));
});

it('creates the log group first when allowed', function (): void {
    $client = (new FakeHttpClient)->push(
        awsError('com.amazonaws.logs#ResourceNotFoundException', 'The specified log group does not exist.'),
        new HttpResponse(200, [], '{}'),
        awsError('ResourceAlreadyExistsException', 'The specified log stream already exists'),
        new HttpResponse(200, [], '{}'),
    );

    cloudWatchDestination($client, ['create_group' => true])->send([jsonLine(1)]);

    expect(array_column(array_map(cloudWatchCall(...), $client->requests), 'target'))->toBe([
        'Logs_20140328.PutLogEvents',
        'Logs_20140328.CreateLogGroup',
        'Logs_20140328.CreateLogStream',
        'Logs_20140328.PutLogEvents',
    ]);
});

it('classifies errors by their AWS type, not the 400', function (string $type, bool $retryable, bool $rejected): void {
    $client = (new FakeHttpClient)->push(awsError($type));

    try {
        cloudWatchDestination($client, ['create_stream' => false])->send([jsonLine(1)]);
        $this->fail('Expected a failure.');
    } catch (DestinationException $error) {
        expect($error->isRetryable())->toBe($retryable)
            ->and($error->isRejected())->toBe($rejected)
            ->and($error->getMessage())->toContain($type);
    }
})->with([
    'throttled' => ['ThrottlingException', true, false],
    'invalid request' => ['InvalidParameterException', false, true],
    'bad credentials' => ['UnrecognizedClientException', false, false],
    'not allowed' => ['AccessDeniedException', false, false],
    'missing stream, creation off' => ['ResourceNotFoundException', false, false],
]);

it('fetches credentials again once when they have expired', function (): void {
    $client = (new FakeHttpClient)->push(awsError('ExpiredTokenException'), new HttpResponse(200, [], '{}'));

    cloudWatchDestination($client)->send([jsonLine(1)]);

    expect($client->requests)->toHaveCount(2);
});

it('reports events CloudWatch skipped as too old or too new', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(200, [], '{"rejectedLogEventsInfo":{"tooOldLogEventEndIndex":1,"tooNewLogEventStartIndex":2}}'));
    $lines = [jsonLine(1), timedLine('2026-12-04T10:00:00.500+00:00', 'kept'), timedLine('2026-12-04T10:00:01.000+00:00', 'future')];

    try {
        cloudWatchDestination($client)->send($lines);
        $this->fail('Expected the skipped events to be reported.');
    } catch (DestinationException $error) {
        expect($error->failedLines())->toBe([$lines[0], $lines[2]])
            ->and($error->isRejected())->toBeTrue();
    }
});

it('asks for credentials when neither keys nor the AWS SDK are there', function (): void {
    expect(fn () => cloudWatchDestination(new FakeHttpClient, ['key' => null, 'secret' => null]))
        ->toThrow(ConfigurationException::class, 'aws/aws-sdk-php');
})->skip(class_exists('Aws\Credentials\CredentialProvider'), 'the AWS SDK is installed');

it('rejects invalid config', function (array $overrides, string $message): void {
    expect(fn () => cloudWatchDestination(new FakeHttpClient, $overrides))->toThrow(ConfigurationException::class, $message);
})->with([
    'bad region' => [['region' => 'Europe'], 'destinations.cloudwatch.region'],
    'bad group' => [['group' => 'my group'], 'destinations.cloudwatch.group'],
    'stream with a colon' => [['stream' => 'web:1'], 'destinations.cloudwatch.stream'],
    'key without secret' => [['secret' => null], 'destinations.cloudwatch.secret'],
    'too many records' => [['max_batch_records' => 20000], 'destinations.cloudwatch.max_batch_records'],
    'unknown key' => [['log_group' => 'x'], 'log_group'],
]);
