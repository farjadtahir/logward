<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Contracts\Destination;
use Logward\Exceptions\DestinationException;
use Logward\Transport\HttpOptions;
use Logward\Transport\HttpRequest;
use Logward\Transport\HttpResponse;
use Logward\Transport\HttpSender;
use Logward\Transport\PayloadChunker;

/**
 * Shared delivery logic for destinations that POST batches over HTTP.
 *
 * A batch is split into chunks that fit the service's limits, and each
 * chunk is sent with retries. If a chunk fails, it and every chunk after it
 * are reported as failed lines, and nothing more is sent in this flush:
 * when one request fails the next one almost always does too, and stopping
 * keeps an outage from costing a full retry cycle per chunk. The exception
 * is a chunk the service refused (400, 413, 422): that is about the payload,
 * so the remaining chunks are still sent.
 *
 * A 413 (payload too large) splits the chunk in half and tries each half,
 * down to single lines. Lines that can never fit are reported without
 * sending them at all.
 *
 * Subclasses only describe their limits and build the request.
 */
abstract class AbstractHttpDestination implements Destination
{
    /** Bodies smaller than this are not worth compressing. */
    private const COMPRESSION_THRESHOLD = 1024;

    public function __construct(
        protected readonly string $name,
        protected readonly HttpSender $sender,
        protected readonly HttpOptions $options,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        if ($lines === []) {
            return;
        }

        ['chunks' => $chunks, 'oversized' => $failed] = PayloadChunker::split(
            $lines,
            $this->maxBatchBytes(),
            $this->maxBatchRecords(),
            $this->perLineOverhead(),
            $this->fixedOverhead(),
        );

        $cause = $failed === [] ? null : DestinationException::deliveryFailed(
            $this->name,
            sprintf('%d line(s) exceed the %d byte request limit', count($failed), $this->maxBatchBytes()),
            rejected: true,
        );

        foreach ($chunks as $index => $chunk) {
            try {
                $this->sendChunk($chunk);
            } catch (DestinationException $error) {
                $failed = array_merge($failed, $error->failedLines() ?? $chunk);
                $cause = $error;

                // A refused payload says nothing about the service's health, so keep going.
                if ($error->isRejected()) {
                    continue;
                }

                $failed = array_merge($failed, ...array_slice($chunks, $index + 1));

                break;
            }
        }

        if ($cause === null) {
            return;
        }

        if (count($failed) === count($lines)) {
            throw $cause;
        }

        throw DestinationException::partial($this->name, $failed, $cause);
    }

    public function close(): void
    {
        $this->sender->close();
    }

    /**
     * Largest request body, before compression.
     */
    abstract protected function maxBatchBytes(): int;

    abstract protected function maxBatchRecords(): int;

    /**
     * Send one chunk that fits the limits.
     *
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    abstract protected function deliver(array $lines): void;

    /**
     * POST a body with the destination's timeouts and CA bundle.
     *
     * @param  array<string, string>  $headers
     *
     * @throws DestinationException
     */
    protected function postBody(string $url, array $headers, string $body): HttpResponse
    {
        return $this->sender->send(new HttpRequest(
            'POST',
            $url,
            $headers,
            $body,
            $this->options->timeout,
            $this->options->connectTimeout,
            caFile: $this->options->caFile,
        ));
    }

    /**
     * Bytes the encoding adds per line; one comma for a JSON array.
     */
    protected function perLineOverhead(): int
    {
        return 1;
    }

    /**
     * Bytes the encoding adds per request; the brackets of a JSON array.
     */
    protected function fixedOverhead(): int
    {
        return 2;
    }

    /**
     * Join JSON Lines into a JSON array without decoding them.
     *
     * @param  list<string>  $lines
     */
    protected function jsonArray(array $lines, string $linePrefix = ''): string
    {
        $items = [];

        foreach ($lines as $line) {
            // Each line is "{...}\n": drop the newline, and the opening brace when injecting fields.
            $items[] = $linePrefix === '' ? substr($line, 0, -1) : $linePrefix.substr($line, 1, -1);
        }

        return '['.implode(',', $items).']';
    }

    /**
     * Gzip the body when that is enabled and worth it, adding the header.
     *
     * @param  array<string, string>  $headers
     */
    protected function compress(string $body, array &$headers): string
    {
        if (! $this->options->compress || strlen($body) < self::COMPRESSION_THRESHOLD) {
            return $body;
        }

        $compressed = gzencode($body, $this->options->compressionLevel);

        if ($compressed === false) {
            return $body;
        }

        $headers['Content-Encoding'] = 'gzip';

        return $compressed;
    }

    /**
     * @param  list<string>  $lines
     *
     * @throws DestinationException
     */
    private function sendChunk(array $lines): void
    {
        try {
            $this->deliver($lines);
        } catch (DestinationException $error) {
            if ($error->status() !== 413) {
                throw $error;
            }

            if (count($lines) === 1) {
                throw DestinationException::deliveryFailed($this->name, 'a single line is larger than the service accepts', previous: $error, status: 413, rejected: true);
            }

            $this->sendHalves($lines);
        }
    }

    /**
     * @param  list<string>  $lines
     *
     * @throws DestinationException With failedLines set to exactly what was not delivered.
     */
    private function sendHalves(array $lines): void
    {
        [$first, $second] = array_chunk($lines, max(1, (int) ceil(count($lines) / 2)));

        try {
            $this->sendChunk($first);
        } catch (DestinationException $error) {
            throw DestinationException::partial($this->name, array_merge($error->failedLines() ?? $first, $second), $error);
        }

        try {
            $this->sendChunk($second);
        } catch (DestinationException $error) {
            throw DestinationException::partial($this->name, $error->failedLines() ?? $second, $error);
        }
    }
}
