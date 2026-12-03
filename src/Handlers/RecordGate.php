<?php

declare(strict_types=1);

namespace Logward\Handlers;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Logward\Config\GateSettings;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Decides, before any processing, which records go through.
 *
 * Three independent controls, applied in this order:
 *  1. Sampling keeps a share of each level, for example 10% of debug.
 *  2. Deduplication folds a run of identical records (same level, channel
 *     and message) into the first one plus a "repeated N times" summary.
 *  3. The rate limit caps records per second in this process, so a bug
 *     that logs in a tight loop cannot flood disk, network or bill. Dropped
 *     records are counted and reported in a single warning.
 *
 * All state is per process and costs a few comparisons per record.
 * Summaries are ordinary records, so they are redacted and delivered like
 * any other.
 */
final class RecordGate
{
    private ?string $lastKey = null;

    private ?LogRecord $lastRecord = null;

    private int $repeats = 0;

    private int $window = 0;

    private int $admittedInWindow = 0;

    private int $droppedInWindow = 0;

    private ?string $lastRecordChannel = null;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(): float */
    private readonly Closure $random;

    /**
     * @param  (Closure(): float)|null  $clock  Current time in seconds; injectable for tests.
     * @param  (Closure(): float)|null  $random  A number in [0, 1); injectable for tests.
     */
    public function __construct(
        private readonly GateSettings $settings,
        ?Closure $clock = null,
        ?Closure $random = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->random = $random ?? static fn (): float => mt_rand() / (mt_getrandmax() + 1);
    }

    /**
     * The records to handle now: none, this one, or summaries followed by this one.
     *
     * @return list<LogRecord>
     */
    public function admit(LogRecord $record): array
    {
        $rate = $this->settings->sampling[$record->level->value] ?? 1.0;

        if ($rate < 1.0 && ($this->random)() >= $rate) {
            return [];
        }

        $out = [];

        if ($this->settings->dedupe) {
            $key = $record->level->value."\0".$record->channel."\0".$record->message;

            if ($key === $this->lastKey) {
                $this->repeats++;

                return [];
            }

            $summary = $this->repeatSummary();

            if ($summary !== null) {
                $out[] = $summary;
            }

            $this->lastKey = $key;
            $this->lastRecord = $record;
        }

        if ($this->settings->rateLimit > 0) {
            $summary = $this->advanceWindow($record->channel);

            if ($summary !== null) {
                $out[] = $summary;
            }

            if ($this->admittedInWindow >= $this->settings->rateLimit) {
                $this->droppedInWindow++;

                return $out;
            }

            $this->admittedInWindow++;
        }

        $out[] = $record;

        return $out;
    }

    /**
     * Summaries still owed, for example at the end of a request.
     *
     * @return list<LogRecord>
     */
    public function drain(): array
    {
        $out = [];
        $repeat = $this->repeatSummary();

        if ($repeat !== null) {
            $out[] = $repeat;
        }

        // The next record after a drain starts a fresh run.
        $this->lastKey = null;
        $this->lastRecord = null;

        if ($this->droppedInWindow > 0 && $this->lastRecordChannel !== null) {
            $out[] = $this->rateSummary($this->lastRecordChannel);
            $this->droppedInWindow = 0;
        }

        return $out;
    }

    private function repeatSummary(): ?LogRecord
    {
        if ($this->repeats === 0 || $this->lastRecord === null) {
            return null;
        }

        $last = $this->lastRecord;
        $summary = $this->summary($last->channel, $last->level, sprintf('Previous message repeated %d more time(s): %s', $this->repeats, $last->message));
        $this->repeats = 0;

        return $summary;
    }

    private function advanceWindow(string $channel): ?LogRecord
    {
        $this->lastRecordChannel = $channel;
        $second = (int) ($this->clock)();

        if ($second === $this->window) {
            return null;
        }

        $summary = $this->droppedInWindow > 0 ? $this->rateSummary($channel) : null;
        $this->window = $second;
        $this->admittedInWindow = 0;
        $this->droppedInWindow = 0;

        return $summary;
    }

    private function rateSummary(string $channel): LogRecord
    {
        return $this->summary($channel, Level::Warning, sprintf(
            'Logward dropped %d record(s) over the rate limit of %d per second.',
            $this->droppedInWindow,
            $this->settings->rateLimit,
        ));
    }

    private function summary(string $channel, Level $level, string $message): LogRecord
    {
        $time = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', ($this->clock)())) ?: new DateTimeImmutable;

        return new LogRecord($time->setTimezone(new DateTimeZone('UTC')), $channel, $level, $message, ['logward' => 'summary']);
    }
}
