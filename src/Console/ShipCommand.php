<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Config\DeliveryMode;
use Logward\Delivery\DestinationResolver;
use Logward\Delivery\ShipResult;
use Logward\Delivery\SpoolShipper;
use Logward\Exceptions\LogwardException;
use Logward\Security\LineEncrypter;

/**
 * Sends spooled batches to their destinations. Runs as a long lived worker
 * (under Supervisor or similar) or from the scheduler with --max-time.
 *
 * Several copies can run at once; a lock per destination keeps them from
 * sending the same batch twice.
 */
final class ShipCommand extends Command
{
    protected $signature = 'logward:ship
        {--channel=* : Only these channels (default: every channel in spool mode)}
        {--once : Make one pass and exit}
        {--max-time=0 : Stop after this many seconds (0 runs until stopped)}
        {--sleep=2 : Seconds to wait when there is nothing to send}';

    protected $description = 'Send spooled Logward batches to their destinations';

    private bool $stopping = false;

    public function handle(DestinationResolver $resolver): int
    {
        try {
            $targets = $this->targets($resolver);
            $spool = $resolver->spool();
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if ($targets === []) {
            $this->info('No channel uses spool delivery, so there is nothing to ship.');

            return self::SUCCESS;
        }

        $this->listenForStopSignals();

        $shipper = new SpoolShipper(
            $spool->shipBatchRecords,
            // Given whenever a key exists, so files spooled while encryption was on stay readable after it is turned off.
            $spool->encryptionKeys === null ? null : new LineEncrypter($spool->encryptionKeys),
            $spool->encrypt,
        );
        $maxTime = $this->integerOption('max-time', 0);
        $sleep = max(1, $this->integerOption('sleep', 2));
        $started = time();

        do {
            $busy = false;

            foreach ($targets as [$channel, $name]) {
                $busy = $this->drain($resolver, $shipper, $spool->directory($channel, $name), $channel, $name) || $busy;
            }

            if ($this->option('once') || $this->stopping || ($maxTime > 0 && time() - $started >= $maxTime)) {
                break;
            }

            if (! $busy) {
                $this->pause($sleep);
            }
        } while (! $this->stopping);

        return self::SUCCESS;
    }

    /**
     * Ship one destination until its spool is empty or a send fails.
     *
     * @return bool Whether anything was sent.
     */
    private function drain(DestinationResolver $resolver, SpoolShipper $shipper, string $directory, string $channel, string $name): bool
    {
        $sentAny = false;

        try {
            $destination = $resolver->destination($channel, $name);
        } catch (LogwardException $error) {
            $this->error("[{$channel}/{$name}] ".$error->getMessage());

            return false;
        }

        do {
            $result = $shipper->shipOnce($directory, $destination);
            $this->report($channel, $name, $result);
            $sentAny = $sentAny || $result->sent > 0;
        } while ($result->sent > 0 && $result->error === null && ! $this->stopping);

        return $sentAny;
    }

    private function report(string $channel, string $name, ShipResult $result): void
    {
        if ($result->isIdle()) {
            return;
        }

        $line = sprintf('[%s/%s] sent %d', $channel, $name, $result->sent);

        if ($result->kept > 0) {
            $line .= ", kept {$result->kept} for retry";
        }

        if ($result->deadLettered > 0) {
            $line .= ", moved {$result->deadLettered} refused line(s) to the failed folder";
        }

        if ($result->error !== null) {
            $this->warn($line.': '.$result->error);

            return;
        }

        $this->line($line);
    }

    /**
     * Every network destination of every channel to ship.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function targets(DestinationResolver $resolver): array
    {
        $option = $this->option('channel');
        $only = is_array($option) ? array_values(array_filter($option, 'is_string')) : [];
        $channels = $only !== [] ? $only : $resolver->compiler()->channelNames();
        $targets = [];

        foreach ($channels as $channel) {
            $settings = $resolver->settings($channel);

            if ($settings->delivery !== DeliveryMode::Spool) {
                continue;
            }

            foreach ($settings->destinations as $name => $config) {
                if (($config['driver'] ?? null) !== 'file') {
                    $targets[] = [$channel, $name];
                }
            }
        }

        return $targets;
    }

    private function integerOption(string $name, int $default): int
    {
        $value = $this->option($name);

        return is_string($value) && preg_match('/^\d+$/', $value) === 1 ? (int) $value : $default;
    }

    private function listenForStopSignals(): void
    {
        if (! extension_loaded('pcntl')) {
            return;
        }

        $this->trap([SIGINT, SIGTERM], function (): void {
            // Finish the batch in flight, then stop.
            $this->stopping = true;
        });
    }

    private function pause(int $seconds): void
    {
        for ($i = 0; $i < $seconds * 10 && ! $this->stopping; $i++) {
            usleep(100_000);
        }
    }
}
