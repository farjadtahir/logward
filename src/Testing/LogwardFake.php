<?php

declare(strict_types=1);

namespace Logward\Testing;

use Closure;
use Logward\Contracts\Destination;
use PHPUnit\Framework\Assert;

/**
 * Captures what Logward would send, for an application's own tests.
 *
 * Created by Logward::fake(). Every destination is replaced by an in memory
 * recorder, while correlation, profiles, redaction, sampling and the rest
 * of the channel still run as configured. So the records here are exactly
 * what Datadog, Azure or a file would have received, which makes it easy to
 * assert that personal data never leaves the app.
 *
 * Methods that take a destination accept its name ("datadog") or a channel
 * and name ("production/datadog"); null means every destination. Methods
 * that take a match accept a message (compared exactly) or a closure that
 * receives each record as an array and returns true when it matches.
 */
final class LogwardFake
{
    /** @var array<string, RecordingDestination> "channel/destination" to its recorder. */
    private array $destinations = [];

    /**
     * @param  Closure(): void  $flush  Writes out every buffered record.
     */
    public function __construct(private readonly Closure $flush) {}

    /**
     * The recorder standing in for one destination of one channel.
     */
    public function destination(string $channel, string $name): Destination
    {
        return $this->destinations["{$channel}/{$name}"] ??= new RecordingDestination($channel, $name);
    }

    /**
     * Every record sent so far, decoded, oldest first. Each has timestamp,
     * level, channel and message, plus context and extra when not empty.
     *
     * @return list<array<string, mixed>>
     */
    public function records(?string $destination = null): array
    {
        $records = [];

        foreach ($this->lines($destination) as $line) {
            /** @var array<string, mixed> $record */
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $records[] = $record;
        }

        return $records;
    }

    /**
     * Every line sent so far, exactly as a destination would receive it.
     *
     * @return list<string>
     */
    public function lines(?string $destination = null): array
    {
        ($this->flush)();

        $lines = [];

        foreach ($this->destinations as $key => $recorder) {
            if ($destination === null || $destination === $key || $destination === $recorder->name()) {
                array_push($lines, ...$recorder->lines());
            }
        }

        return $lines;
    }

    /**
     * @param  string|Closure(array<string, mixed>): bool  $match
     */
    public function assertLogged(string|Closure $match, ?string $destination = null): void
    {
        Assert::assertNotEmpty(
            $this->matching($match, $destination),
            'No matching record was sent. '.$this->summary($destination),
        );
    }

    /**
     * @param  string|Closure(array<string, mixed>): bool  $match
     */
    public function assertLoggedTimes(string|Closure $match, int $times, ?string $destination = null): void
    {
        $count = count($this->matching($match, $destination));

        Assert::assertSame($times, $count, "Expected {$times} matching record(s), {$count} sent. ".$this->summary($destination));
    }

    /**
     * @param  string|Closure(array<string, mixed>): bool  $match
     */
    public function assertNotLogged(string|Closure $match, ?string $destination = null): void
    {
        $count = count($this->matching($match, $destination));

        Assert::assertSame(0, $count, "{$count} matching record(s) were sent, none expected.");
    }

    public function assertNothingLogged(?string $destination = null): void
    {
        $count = count($this->lines($destination));

        Assert::assertSame(0, $count, "{$count} record(s) were sent, none expected. ".$this->summary($destination));
    }

    /**
     * Asserts that a piece of text, such as an email address or a token,
     * appears in no line sent to any destination: not in the message, the
     * context or the extra fields.
     */
    public function assertNeverSent(string $text): void
    {
        // Lines are JSON, so quotes, backslashes and control characters in
        // the text appear escaped; look for that form too.
        $escaped = substr((string) json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
        $count = 0;

        foreach ($this->lines() as $line) {
            if (str_contains($line, $text) || ($escaped !== '' && str_contains($line, $escaped))) {
                $count++;
            }
        }

        Assert::assertSame(0, $count, "\"{$text}\" was sent in {$count} line(s).");
    }

    /**
     * @param  string|Closure(array<string, mixed>): bool  $match
     * @return list<array<string, mixed>>
     */
    private function matching(string|Closure $match, ?string $destination): array
    {
        $test = is_string($match)
            ? static fn (array $record): bool => ($record['message'] ?? null) === $match
            : $match;

        return array_values(array_filter($this->records($destination), $test));
    }

    /**
     * The messages sent, to show in a failed assertion.
     */
    private function summary(?string $destination): string
    {
        $messages = array_map(
            static fn (array $record): string => sprintf('[%s] %s', is_string($record['level'] ?? null) ? $record['level'] : '?', is_string($record['message'] ?? null) ? $record['message'] : ''),
            $this->records($destination),
        );

        if ($messages === []) {
            return 'Nothing was sent.';
        }

        $shown = array_slice($messages, 0, 10);
        $more = count($messages) - count($shown);

        return "Sent:\n  ".implode("\n  ", $shown).($more > 0 ? "\n  and {$more} more" : '');
    }
}
