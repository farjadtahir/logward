<?php

declare(strict_types=1);

namespace Logward\Tests\Fakes;

use Closure;
use Logward\Contracts\HttpClient;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;
use Logward\Transport\TransportException;

/**
 * Records requests and answers them from a script, without any network.
 *
 * Queue responses with push(); once the queue is empty every request gets
 * the fallback answer (202 by default). A Closure in the queue or as the
 * fallback is called with the request, so a test can answer by content.
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    public int $closed = 0;

    /** @var list<HttpResponse|TransportException|Closure(HttpRequest): (HttpResponse|TransportException)> */
    private array $queue = [];

    /** @var HttpResponse|TransportException|Closure(HttpRequest): (HttpResponse|TransportException) */
    private HttpResponse|TransportException|Closure $fallback;

    public function __construct()
    {
        $this->fallback = new HttpResponse(202);
    }

    /**
     * @param  HttpResponse|TransportException|Closure(HttpRequest): (HttpResponse|TransportException)  ...$answers
     */
    public function push(HttpResponse|TransportException|Closure ...$answers): self
    {
        array_push($this->queue, ...$answers);

        return $this;
    }

    /**
     * @param  HttpResponse|TransportException|Closure(HttpRequest): (HttpResponse|TransportException)  $answer
     */
    public function always(HttpResponse|TransportException|Closure $answer): self
    {
        $this->fallback = $answer;

        return $this;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $answer = array_shift($this->queue) ?? $this->fallback;

        if ($answer instanceof Closure) {
            $answer = $answer($request);
        }

        if ($answer instanceof TransportException) {
            throw $answer;
        }

        return $answer;
    }

    public function close(): void
    {
        $this->closed++;
    }

    /**
     * The JSON records in a request body, unzipping it if needed.
     *
     * @return list<array<string, mixed>>
     */
    public static function records(HttpRequest $request): array
    {
        $body = ($request->headers['Content-Encoding'] ?? null) === 'gzip'
            ? (string) gzdecode($request->body)
            : $request->body;

        if (str_starts_with($body, '[')) {
            /** @var list<array<string, mixed>> */
            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        }

        $records = [];

        foreach (array_filter(explode("\n", $body)) as $line) {
            /** @var array<string, mixed> $record */
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $records[] = $record;
        }

        return $records;
    }
}
