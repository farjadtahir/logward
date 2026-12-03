<?php

declare(strict_types=1);

namespace Logward\Security;

/**
 * Checks hash chained log lines, one at a time, in file order.
 *
 * Lines are fed in with check() so files of any size can be verified with
 * memory that grows only with the number of writer streams, not lines.
 * Pass every file of a period in date order, plus the fallback file, to get
 * the most complete check.
 *
 * Detected: edited lines, inserted lines, lines deleted from the middle of
 * a stream, reordered lines, and lines signed with an unknown key.
 */
final class ChainVerifier
{
    /** Stop collecting problem messages past this many; the count keeps going. */
    private const MAX_MESSAGES = 100;

    /** @var array<string, array{seq: int, mac: string}> Last verified link per stream. */
    private array $streams = [];

    private int $records = 0;

    private int $unchained = 0;

    private int $problemCount = 0;

    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $notes = [];

    public function __construct(private readonly KeyRing $keys) {}

    /**
     * @param  string  $location  Where the line came from, for messages, such as "app-2026-12-04.log:118".
     */
    public function check(string $line, string $location): void
    {
        if (trim($line) === '') {
            return;
        }

        $this->records++;
        $chain = HashChain::split($line)['chain'];

        if ($chain === null) {
            $this->unchained++;

            return;
        }

        $key = $this->keys->get($chain['kid']);

        if ($key === null) {
            $this->problem("{$location}: signed with unknown key \"{$chain['kid']}\".");

            return;
        }

        $expected = HashChain::mac($key, $chain['body'], $chain['kid'], $chain['sid'], $chain['seq'], $chain['prev']);

        if (! hash_equals($expected, $chain['mac'])) {
            $this->problem("{$location}: line was altered (mac does not match).");

            return;
        }

        $sid = $chain['sid'];
        $last = $this->streams[$sid] ?? null;

        if ($last === null) {
            if ($chain['seq'] !== 0) {
                $this->note("Stream {$sid} starts at line {$chain['seq']} in {$location}; earlier lines are in an older file or missing.");
            }
        } elseif ($chain['seq'] !== $last['seq'] + 1) {
            $this->problem(sprintf(
                '%s: stream %s jumps from line %d to %d (%s).',
                $location,
                $sid,
                $last['seq'],
                $chain['seq'],
                $chain['seq'] > $last['seq'] ? 'lines missing' : 'lines out of order or repeated',
            ));
        } elseif (! hash_equals($last['mac'], $chain['prev'])) {
            $this->problem("{$location}: stream {$sid} line {$chain['seq']} does not follow the line before it.");
        }

        // Continue from this link either way, so one break is reported once
        // instead of failing every later line in the stream.
        $this->streams[$sid] = ['seq' => $chain['seq'], 'mac' => $chain['mac']];
    }

    public function report(): VerificationReport
    {
        $problems = $this->problems;

        if ($this->problemCount > count($problems)) {
            $problems[] = sprintf('... and %d more problems.', $this->problemCount - count($problems));
        }

        return new VerificationReport($this->records, count($this->streams), $this->unchained, $problems, $this->notes);
    }

    private function problem(string $message): void
    {
        $this->problemCount++;

        if (count($this->problems) < self::MAX_MESSAGES) {
            $this->problems[] = $message;
        }
    }

    private function note(string $message): void
    {
        if (count($this->notes) < self::MAX_MESSAGES) {
            $this->notes[] = $message;
        }
    }
}
