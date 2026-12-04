<?php

declare(strict_types=1);

use Logward\Destinations\ElasticsearchDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;

/**
 * @param  array<string, mixed>  $overrides
 */
function elasticDestination(FakeHttpClient $client, array $overrides = []): ElasticsearchDestination
{
    return ElasticsearchDestination::fromConfig('elastic', array_replace([
        'url' => 'https://search.example.com:9200/',
        'api_key' => 'ZW5jb2RlZA==',
        'retry' => ['attempts' => 1],
    ], $overrides), fakeHttp($client));
}

/**
 * The documents of a bulk request, without the action lines.
 *
 * @return list<array<string, mixed>>
 */
function elasticDocuments(HttpRequest $request): array
{
    $body = ($request->headers['Content-Encoding'] ?? null) === 'gzip' ? (string) gzdecode($request->body) : $request->body;
    $lines = explode("\n", rtrim($body, "\n"));
    $documents = [];

    foreach ($lines as $index => $line) {
        if ($index % 2 === 0) {
            expect($line)->toBe('{"create":{}}');
        } else {
            $documents[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    }

    return $documents;
}

/**
 * A bulk response with one item per status.
 */
function bulkResponse(int ...$statuses): HttpResponse
{
    $items = array_map(static fn (int $status): array => ['create' => $status < 300
        ? ['status' => $status]
        : ['status' => $status, 'error' => ['type' => $status === 429 ? 'es_rejected_execution_exception' : 'document_parsing_exception', 'reason' => 'failed to parse field [context.user]']]], $statuses);

    return new HttpResponse(200, [], (string) json_encode(['errors' => max($statuses) >= 300, 'items' => $items]));
}

it('posts create actions with @timestamp to the index bulk endpoint', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(201, 201));

    elasticDestination($client)->send([jsonLine(1), jsonLine(2)]);

    $request = $client->requests[0];
    $documents = elasticDocuments($request);

    expect($request->url)->toBe('https://search.example.com:9200/logs-laravel-default/_bulk?filter_path=errors,items.*.status,items.*.error.type,items.*.error.reason')
        ->and($request->headers['Content-Type'])->toBe('application/x-ndjson')
        ->and($request->headers['Authorization'])->toBe('ApiKey ZW5jb2RlZA==')
        ->and($documents)->toHaveCount(2)
        ->and($documents[0])->toBe(['@timestamp' => '2026-12-04T10:00:00.000+00:00', 'level' => 'info', 'channel' => 'test', 'message' => 'event 1']);
});

it('stamps lines that have no timestamp of their own', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(201));

    elasticDestination($client)->send(['{"_enc":{"v":1}}'."\n"]);

    $document = elasticDocuments($client->requests[0])[0];

    expect($document['@timestamp'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($document['_enc'])->toBe(['v' => 1]);
});

it('reports only the documents that failed', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(201, 400, 429));
    $lines = [jsonLine(1), jsonLine(2), jsonLine(3)];

    try {
        elasticDestination($client)->send($lines);
        $this->fail('Expected a partial failure.');
    } catch (DestinationException $error) {
        expect($error->failedLines())->toBe([jsonLine(3), jsonLine(2)])
            ->and($error->isRetryable())->toBeTrue()
            ->and($error->getMessage())->toContain('2 document(s) failed (document_parsing_exception: failed to parse field [context.user])')
            ->and(substr_count($error->getMessage(), 'delivered part of a batch'))->toBe(1);
    }
});

it('treats documents refused for their content as rejected', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(400, 400));

    try {
        elasticDestination($client)->send([jsonLine(1), jsonLine(2)]);
        $this->fail('Expected a failure.');
    } catch (DestinationException $error) {
        expect($error->isRejected())->toBeTrue()
            ->and($error->isRetryable())->toBeFalse();
    }
});

it('sends everything again when an error response does not match the batch', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(429));

    try {
        elasticDestination($client)->send([jsonLine(1), jsonLine(2)]);
        $this->fail('Expected a failure.');
    } catch (DestinationException $error) {
        expect($error->isRetryable())->toBeTrue()
            ->and($error->getMessage())->toContain('one result per document');
    }
});

it('uses the index, pipeline and basic auth from config', function (): void {
    $client = (new FakeHttpClient)->push(bulkResponse(201));

    elasticDestination($client, ['api_key' => null, 'username' => 'elastic', 'password' => 'secret', 'index' => 'app-logs', 'pipeline' => 'add geo'])
        ->send([jsonLine(1)]);

    expect($client->requests[0]->url)->toEndWith('/app-logs/_bulk?filter_path=errors,items.*.status,items.*.error.type,items.*.error.reason&pipeline=add%20geo')
        ->and($client->requests[0]->headers['Authorization'])->toBe('Basic '.base64_encode('elastic:secret'));
});

it('rejects invalid config', function (array $overrides, string $message): void {
    expect(fn () => elasticDestination(new FakeHttpClient, $overrides))->toThrow(ConfigurationException::class, $message);
})->with([
    'uppercase index' => [['index' => 'Logs'], 'destinations.elastic.index'],
    'index with a slash' => [['index' => 'logs/x'], 'destinations.elastic.index'],
    'api key and basic auth' => [['username' => 'elastic'], 'destinations.elastic.api_key'],
    'plain http' => [['url' => 'http://search:9200'], 'allow_http'],
    'unknown key' => [['indices' => 'x'], 'indices'],
]);
