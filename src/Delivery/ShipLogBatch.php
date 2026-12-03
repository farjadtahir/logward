<?php

declare(strict_types=1);

namespace Logward\Delivery;

use Illuminate\Bus\Queueable;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Logward\Config\QueueSettings;
use Logward\Exceptions\DestinationException;
use Throwable;

/**
 * A queued batch of log lines for one destination of one channel.
 *
 * The job never throws. A failing job that threw would be reported through
 * the application's logger, which could create a new log batch, which
 * could fail the same way, around and around. Instead:
 *  - a temporary failure releases the job to try again after a backoff;
 *  - after a partial failure, a new job carries only the undelivered lines;
 *  - a refused payload, or the last attempt, goes to the fallback file.
 *
 * Lines are already formatted, redacted and (if configured) encrypted when
 * they are queued, so the queue never holds more than the destination
 * would receive.
 */
final class ShipLogBatch implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries;

    /**
     * @param  list<string>  $lines
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $destination,
        public readonly array $lines,
        int $tries,
    ) {
        $this->tries = max(1, $tries);
    }

    /**
     * @param  list<string>  $lines
     */
    public static function make(string $channel, string $destination, array $lines, QueueSettings $settings, int $tries): self
    {
        $job = new self($channel, $destination, $lines, $tries);
        $job->onConnection($settings->connection);
        $job->onQueue($settings->queue);

        return $job;
    }

    public function handle(DestinationResolver $resolver, Dispatcher $bus): void
    {
        try {
            $resolver->destination($this->channel, $this->destination)->send($this->lines);
        } catch (DestinationException $error) {
            $this->recover($resolver, $bus, $error);
        } catch (Throwable $error) {
            // For example a config error in the worker; keep the lines.
            $this->toFallback($resolver, $this->lines, $error);
        }
    }

    /**
     * Called by the worker if the job dies in a way handle() could not catch, such as a timeout.
     */
    public function failed(?Throwable $error): void
    {
        try {
            $resolver = Container::getInstance()->make(DestinationResolver::class);
            $resolver->fallback($this->channel)->write(
                $this->lines,
                $this->destination,
                $error ?? DestinationException::deliveryFailed($this->destination, 'queued job failed'),
            );
        } catch (Throwable) {
            // Nothing left to report to; the worker records the failed job itself.
        }
    }

    private function recover(DestinationResolver $resolver, Dispatcher $bus, DestinationException $error): void
    {
        $failed = $error->failedLines() ?? $this->lines;
        $attempt = $this->attempts();
        // The sync driver runs jobs inline and cannot release them, so there is no later attempt to wait for.
        $canRetry = ! $error->isRejected()
            && $attempt < $this->tries
            && $this->job !== null
            && ! ($this->job instanceof SyncJob);

        if (! $canRetry) {
            $this->toFallback($resolver, $failed, $error);

            return;
        }

        try {
            $settings = $resolver->settings($this->channel)->queue ?? new QueueSettings;
            $delay = $settings->backoffFor($attempt);

            if (count($failed) === count($this->lines)) {
                $this->release($delay);

                return;
            }

            // Part was delivered: finish this job and queue only the rest, with the attempts it has left.
            $next = self::make($this->channel, $this->destination, $failed, $settings, $this->tries - $attempt);
            $next->delay($delay);
            $bus->dispatch($next);
        } catch (Throwable $dispatchError) {
            $this->toFallback($resolver, $failed, $dispatchError);
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private function toFallback(DestinationResolver $resolver, array $lines, Throwable $reason): void
    {
        try {
            $resolver->fallback($this->channel)->write($lines, $this->destination, $reason);
        } catch (Throwable) {
            // The fallback writer never throws; this only covers a broken channel config.
        }
    }
}
