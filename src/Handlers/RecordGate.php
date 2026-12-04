<?php

declare(strict_types=1);

namespace Logward\Handlers;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Logward\Config\GateSettings;
use Logward\Contracts\StateStore;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Decides, before any processing, which records go through.
 *
 * Three independent controls, applied in this order:
 *  1. Sampling keeps a share of each level, for example 10% of debug.
 *  2. Deduplication folds a run of identical records (same level, channel
 *     and message) into the first one plus a "repeated N times" summary.
 *  3. The rate limit caps records per second, so a bug that logs in a
 *     tight loop cannot flood disk, network or bill. By default it counts
 *     per process; with rate_limit_scope "shared" every worker counts
 *     against one total in the state store. Dropped records are counted and
 *     reported in a single warning.
 *
 * Shared counting reserves blocks of a tenth of the limit at a time, so it
 * costs one cache call per block rather than one per record. Tokens left
 * in a block when the second ends are not used, so the shared total can
 * fall slightly short of the limit, never above it. If the store is
 * unavailable, the gate falls back to counting in this process.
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

    /** Shared mode: records this process may still admit from its reserved block. */
    private int $tokens = 0;

    /** Shared mode: the limit for this second is used up by all workers together. */
    private bool $windowExhausted = false;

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
        private readonly ?StateStore $store = null,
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

            if (! $this->takeToken($record->channel)) {
                $this->droppedInWindow++;

                return $out;
            }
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
        $this->tokens = 0;
        $this->windowExhausted = false;

        return $summary;
    }

    /**
     * Whether one more record fits in this second's limit.
     */
    private function takeToken(string $channel): bool
    {
        if (! $this->settings->sharedRateLimit || $this->store === null) {
            return $this->takeLocalToken();
        }

        if ($this->tokens > 0) {
            $this->tokens--;

            return true;
        }

        if ($this->windowExhausted) {
            return false;
        }

        $limit = $this->settings->rateLimit;
        $block = max(1, intdiv($limit, 10));
        $total = $this->store->increment("rate:{$channel}:{$this->window}", $block, 5);

        if ($total === null) {
            return $this->takeLocalToken();
        }

        $before = $total - $block;

        if ($before >= $limit) {
            $this->windowExhausted = true;

            return false;
        }

        // This record uses one token from the block; the rest are kept for the next records.
        $this->tokens = min($block, $limit - $before) - 1;

        return true;
    }

    private function takeLocalToken(): bool
    {
        if ($this->admittedInWindow >= $this->settings->rateLimit) {
            return false;
        }

        $this->admittedInWindow++;

        return true;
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
