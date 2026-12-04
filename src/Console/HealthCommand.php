<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Config\ChannelSettings;
use Logward\Config\DeliveryMode;
use Logward\Contracts\StateStore;
use Logward\Delivery\DestinationResolver;
use Logward\Delivery\SpoolDestination;
use Logward\Delivery\SpoolShipper;
use Logward\Support\FallbackWriter;
use Logward\Support\Quietly;
use Logward\Transport\CircuitBreaker;
use Throwable;

/**
 * Checks that logs are flowing, for monitoring: exits with 1 when a
 * channel's config is broken, a destination is paused by its circuit
 * breaker, or the spool is too far behind. Fallback files and refused
 * batches are warnings (or failures with --fail-on-fallback).
 *
 * It only reads state; nothing is sent, so it is safe to run every minute.
 */
final class HealthCommand extends Command
{
    private const OK = 'ok';

    private const WARN = 'warn';

    private const FAIL = 'fail';

    protected $signature = 'logward:health
        {--channel=* : Check only these channels}
        {--max-spool-age=600 : Seconds the oldest spooled batch may wait before it counts as a failure}
        {--max-spool-batches=1000 : Spooled batches per destination before it counts as a failure}
        {--fail-on-fallback : Count fallback files and refused batches as failures, not warnings}
        {--json : Print the result as JSON}';

    protected $description = 'Check that Logward destinations are healthy, for monitoring';

    /** @var list<array{status: string, channel: string, destination: string, check: string, detail: string}> */
    private array $results = [];

    public function handle(DestinationResolver $resolver, StateStore $state): int
    {
        $this->results = [];

        try {
            $channels = $this->channels($resolver);
        } catch (Throwable $error) {
            $this->record(self::FAIL, '', '', 'config', $error->getMessage());

            return $this->report();
        }

        foreach ($channels as $channel) {
            try {
                $settings = $resolver->settings($channel);
            } catch (Throwable $error) {
                $this->record(self::FAIL, $channel, '', 'config', $error->getMessage());

                continue;
            }

            foreach ($settings->destinations as $name => $config) {
                $this->checkCircuit($state, $settings, $name);
                $this->checkSpool($resolver, $settings, $name, $config);
                $this->checkFallback($settings, $name);
            }
        }

        return $this->report();
    }

    /**
     * @return list<string>
     */
    private function channels(DestinationResolver $resolver): array
    {
        $all = $resolver->compiler()->channelNames();
        $wanted = array_values(array_filter((array) $this->option('channel'), 'is_string'));

        if ($wanted === []) {
            return $all;
        }

        foreach (array_diff($wanted, $all) as $unknown) {
            $this->record(self::FAIL, $unknown, '', 'config', 'no such channel in config/logward.php');
        }

        return array_values(array_intersect($all, $wanted));
    }

    private function checkCircuit(StateStore $state, ChannelSettings $settings, string $name): void
    {
        $seconds = (new CircuitBreaker($state, 'circuit:'.$name))->secondsUntilClosed();

        if ($seconds !== null) {
            $this->record(self::FAIL, $settings->name, $name, 'circuit', "paused after repeated failures; next try in {$seconds}s");
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function checkSpool(DestinationResolver $resolver, ChannelSettings $settings, string $name, array $config): void
    {
        if ($settings->delivery !== DeliveryMode::Spool || ($config['driver'] ?? null) === 'file') {
            return;
        }

        $directory = $resolver->spool()->directory($settings->name, $name);
        $pending = SpoolShipper::pendingFiles($directory);
        $maxBatches = $this->intOption('max-spool-batches', 1000);
        $maxAge = $this->intOption('max-spool-age', 600);

        if (count($pending) > $maxBatches) {
            $this->record(self::FAIL, $settings->name, $name, 'spool', sprintf('%d batches waiting (limit %d)', count($pending), $maxBatches));
        }

        $oldest = $pending === [] ? null : SpoolDestination::writtenAt($pending[0]);

        if ($oldest !== null && microtime(true) - $oldest > $maxAge) {
            $this->record(self::FAIL, $settings->name, $name, 'spool', sprintf('oldest batch has waited %ds (limit %ds); is logward:ship running?', (int) (microtime(true) - $oldest), $maxAge));
        }

        $refused = count(SpoolShipper::pendingFiles($directory.DIRECTORY_SEPARATOR.SpoolShipper::FAILED_DIRECTORY));

        if ($refused > 0) {
            $this->record($this->fallbackStatus(), $settings->name, $name, 'refused', "{$refused} batch(es) the service refused, in the spool's failed folder");
        }
    }

    private function checkFallback(ChannelSettings $settings, string $name): void
    {
        if ($settings->fallbackPath === null) {
            return;
        }

        $path = FallbackWriter::pathFor($settings->fallbackPath, $name);

        foreach ([$path, FallbackWriter::encryptedPath($path), FallbackWriter::encryptedPath($path).'.undecryptable'] as $file) {
            $bytes = is_file($file) ? (int) Quietly::run(static fn (): int|false => filesize($file))[0] : 0;

            if ($bytes > 0) {
                $this->record($this->fallbackStatus(), $settings->name, $name, 'fallback', "{$file} holds {$bytes} bytes; run logward:replay");
            }
        }
    }

    private function fallbackStatus(): string
    {
        return $this->option('fail-on-fallback') ? self::FAIL : self::WARN;
    }

    private function record(string $status, string $channel, string $destination, string $check, string $detail): void
    {
        $this->results[] = ['status' => $status, 'channel' => $channel, 'destination' => $destination, 'check' => $check, 'detail' => $detail];
    }

    private function report(): int
    {
        $failed = in_array(self::FAIL, array_column($this->results, 'status'), true);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'status' => $failed ? self::FAIL : ($this->results === [] ? self::OK : self::WARN),
                'checks' => $this->results,
            ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        if ($this->results === []) {
            $this->info('All Logward destinations are healthy.');

            return self::SUCCESS;
        }

        $this->table(
            ['Status', 'Channel', 'Destination', 'Check', 'Detail'],
            array_map(static fn (array $result): array => array_values($result), $this->results),
        );

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function intOption(string $name, int $default): int
    {
        $value = $this->option($name);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : $default;
    }
}
