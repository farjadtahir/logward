<?php

declare(strict_types=1);

use Logward\Exceptions\DestinationException;
use Logward\State\MemoryStore;
use Logward\Tests\Fakes\FakeHttpClient;
use Logward\Transport\CircuitBreaker;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;
use Logward\Transport\HttpSender;
use Logward\Transport\PayloadChunker;
use Logward\Transport\RetryPolicy;
use Logward\Transport\TransportException;

/**
 * @param  list<int>  $sleeps  Collects every wait, in milliseconds.
 */
function testSender(FakeHttpClient $client, ?CircuitBreaker $breaker = null, array &$sleeps = [], ?RetryPolicy $retry = null): HttpSender
{
    return new HttpSender($client, $retry ?? new RetryPolicy(3, 100, 1000), $breaker, 'test', function (int $ms) use (&$sleeps): void {
        $sleeps[] = $ms;
    });
}

function testRequest(): HttpRequest
{
    return new HttpRequest('POST', 'https://logs.example.com', [], '[]');
}

it('backs off exponentially with jitter and stops after the last attempt', function (): void {
    $policy = new RetryPolicy(4, 100, 1000);

    foreach (range(1, 50) as $ignored) {
        expect($policy->delayMs(1))->toBeBetween(50, 100)
            ->and($policy->delayMs(2))->toBeBetween(100, 200)
            ->and($policy->delayMs(3))->toBeBetween(200, 400);
    }

    expect($policy->delayMs(4))->toBeNull();
});

it('follows Retry-After only when it fits the maximum wait', function (): void {
    $policy = new RetryPolicy(3, 100, 1000);

    expect($policy->delayMs(1, 0.5))->toBe(500)
        ->and($policy->delayMs(1, 5.0))->toBeNull();
});

it('retries network errors and retryable statuses, then succeeds', function (): void {
    $client = (new FakeHttpClient)->push(new TransportException('timeout'), new HttpResponse(503), new HttpResponse(204));
    $sleeps = [];

    expect(testSender($client, sleeps: $sleeps)->send(testRequest())->status)->toBe(204)
        ->and($client->requests)->toHaveCount(3)
        ->and($sleeps)->toHaveCount(2);
});

it('does not retry client errors', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(403, [], '{"error":"forbidden"}'));

    try {
        testSender($client)->send(testRequest());
        $this->fail('Expected a DestinationException.');
    } catch (DestinationException $error) {
        expect($error->isRetryable())->toBeFalse()
            ->and($error->status())->toBe(403)
            ->and($error->getMessage())->toContain('HTTP 403')->toContain('forbidden')
            ->and($client->requests)->toHaveCount(1);
    }
});

it('reports a retryable failure after the last attempt', function (): void {
    $client = (new FakeHttpClient)->always(new HttpResponse(500));

    expect(fn () => testSender($client)->send(testRequest()))
        ->toThrow(DestinationException::class, 'after 3 attempts');
});

it('honours Retry-After in seconds', function (): void {
    $client = (new FakeHttpClient)->push(new HttpResponse(429, ['retry-after' => '1']), new HttpResponse(200));
    $sleeps = [];

    testSender($client, sleeps: $sleeps)->send(testRequest());

    expect($sleeps)->toBe([1000]);
});

it('opens the circuit after repeated failed batches and skips the network while open', function (): void {
    $now = 1000.0;
    $breaker = new CircuitBreaker(new MemoryStore, 'circuit:test', 2, 30, function () use (&$now): float {
        return $now;
    });
    $client = (new FakeHttpClient)->always(new HttpResponse(500));
    $sender = testSender($client, $breaker, retry: new RetryPolicy(1));

    foreach (range(1, 2) as $ignored) {
        try {
            $sender->send(testRequest());
        } catch (DestinationException) {
        }
    }

    expect($breaker->allows())->toBeFalse()
        ->and(fn () => $sender->send(testRequest()))->toThrow(DestinationException::class, 'circuit open')
        ->and($client->requests)->toHaveCount(2);

    // After the cooldown one try is allowed; one more failure reopens at once.
    $now += 31;
    expect($breaker->allows())->toBeTrue();

    try {
        $sender->send(testRequest());
    } catch (DestinationException) {
    }

    expect($breaker->allows())->toBeFalse();

    // A success after the next cooldown closes it fully.
    $now += 31;
    $client->push(new HttpResponse(200));
    $sender->send(testRequest());
    $breaker->recordFailure();

    expect($breaker->allows())->toBeTrue();
});

it('opens the circuit for a long Retry-After', function (): void {
    $breaker = new CircuitBreaker(new MemoryStore, 'circuit:test', 5, 30);
    $client = (new FakeHttpClient)->push(new HttpResponse(429, ['retry-after' => '120']));

    expect(fn () => testSender($client, $breaker)->send(testRequest()))->toThrow(DestinationException::class)
        ->and($breaker->allows())->toBeFalse();
});

it('does not count a refused payload against the circuit', function (int $status): void {
    $breaker = new CircuitBreaker(new MemoryStore, 'circuit:test', 1, 30);
    $client = (new FakeHttpClient)->push(new HttpResponse($status));

    expect(fn () => testSender($client, $breaker)->send(testRequest()))->toThrow(DestinationException::class)
        ->and($breaker->allows())->toBeTrue();
})->with([400, 413, 422]);

it('still counts bad credentials against the circuit', function (): void {
    $breaker = new CircuitBreaker(new MemoryStore, 'circuit:test', 1, 30);
    $client = (new FakeHttpClient)->push(new HttpResponse(403));

    expect(fn () => testSender($client, $breaker)->send(testRequest()))->toThrow(DestinationException::class)
        ->and($breaker->allows())->toBeFalse();
});

it('splits batches by bytes and records and isolates lines that can never fit', function (): void {
    $lines = ["aaaa\n", "bbbb\n", "cccc\n", str_repeat('x', 50)."\n", "dddd\n"];

    ['chunks' => $chunks, 'oversized' => $oversized] = PayloadChunker::split($lines, 14, 10, 1, 2);

    expect($chunks)->toBe([["aaaa\n", "bbbb\n"], ["cccc\n", "dddd\n"]])
        ->and($oversized)->toHaveCount(1);

    expect(PayloadChunker::split($lines, 1000, 2)['chunks'])->toHaveCount(3);
});

it('reports how long an open circuit stays open without changing it', function (): void {
    $now = 1000.0;
    $store = new MemoryStore;
    $breaker = new CircuitBreaker($store, 'circuit:test', 1, 30, function () use (&$now): float {
        return $now;
    });

    expect($breaker->secondsUntilClosed())->toBeNull();

    $breaker->recordFailure();
    $now += 10.5;

    expect($breaker->secondsUntilClosed())->toBe(20)
        ->and($breaker->secondsUntilClosed())->toBe(20);

    $now += 20;

    expect($breaker->secondsUntilClosed())->toBeNull();
});
