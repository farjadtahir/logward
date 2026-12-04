<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Contracts\Destination;
use Logward\Delivery\DestinationResolver;
use Logward\Exceptions\DestinationException;
use Logward\Exceptions\LogwardException;
use Logward\Support\FallbackWriter;
use Logward\Support\Quietly;

/**
 * Sends the lines in fallback files to their destinations again.
 *
 * Each file is first renamed, so new failures go to a fresh fallback file
 * while the replay runs. Lines that still fail are appended back to the
 * destination's fallback file, ready for the next replay. The replayed copy
 * is kept as "*.replayed-<time>" unless --delete-after is given, which the
 * scheduled replay uses so archives do not pile up.
 *
 * With --all, every destination of every channel that has a fallback file
 * is replayed. A destination that is still down fails fast (its circuit
 * breaker is open), so its lines simply go back to wait for the next run.
 */
final class ReplayCommand extends Command
{
    private const CHUNK = 500;

    protected $signature = 'logward:replay
        {destination? : The destination to send to, as named under "destinations"}
        {--channel=production : The channel the destination belongs to}
        {--all : Replay every destination of every channel}
        {--file= : Replay this file instead of the destination\'s fallback file}
        {--dry-run : Only count the lines}
        {--delete-after : Delete the replayed copy instead of keeping it}';

    protected $description = 'Send Logward fallback files to their destinations again';

    public function handle(DestinationResolver $resolver): int
    {
        if ($this->option('all')) {
            return $this->replayAll($resolver);
        }

        $name = $this->argument('destination');
        $channel = $this->option('channel');

        if (! is_string($name) || $name === '' || ! is_string($channel) || $channel === '') {
            $this->error('Give a destination name, or use --all.');

            return self::FAILURE;
        }

        try {
            $settings = $resolver->settings($channel);
            $resolver->destination($channel, $name);
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $file = $this->option('file');
        $explicitFile = is_string($file) && $file !== '';
        $path = $explicitFile
            ? $file
            : ($settings->fallbackPath === null ? null : FallbackWriter::pathFor($settings->fallbackPath, $name));

        if ($path === null) {
            $this->error("Channel \"{$channel}\" has no fallback file. Use --file.");

            return self::FAILURE;
        }

        if (! $explicitFile && $settings->fallbackPath !== null && ! str_contains($settings->fallbackPath, FallbackWriter::DESTINATION_PLACEHOLDER)) {
            $this->warn('This channel shares one fallback file between destinations; lines meant for other destinations will be sent too.');
        }

        return $this->replay($resolver, $channel, $name, $path) ? self::SUCCESS : self::FAILURE;
    }

    private function replayAll(DestinationResolver $resolver): int
    {
        try {
            $channels = $resolver->compiler()->channelNames();
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $allSent = true;
        $found = false;

        foreach ($channels as $channel) {
            try {
                $settings = $resolver->settings($channel);
            } catch (LogwardException $error) {
                $this->error("[{$channel}] ".$error->getMessage());
                $allSent = false;

                continue;
            }

            $template = $settings->fallbackPath;

            if ($template === null) {
                continue;
            }

            if (! str_contains($template, FallbackWriter::DESTINATION_PLACEHOLDER)) {
                // A shared file cannot be split by destination safely.
                if (is_file($template)) {
                    $this->warn("[{$channel}] skipped: its fallback file is shared between destinations; replay it with a destination name.");
                }

                continue;
            }

            foreach (array_keys($settings->destinations) as $name) {
                $path = FallbackWriter::pathFor($template, $name);

                if (! is_file($path)) {
                    continue;
                }

                $found = true;
                $allSent = $this->replay($resolver, $channel, $name, $path) && $allSent;
            }
        }

        if (! $found) {
            $this->info('No fallback files to replay.');
        }

        return $allSent ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return bool Whether every line was sent.
     */
    private function replay(DestinationResolver $resolver, string $channel, string $name, string $path): bool
    {
        if (! is_file($path)) {
            $this->info("Nothing to replay: {$path} does not exist.");

            return true;
        }

        if ($this->option('dry-run')) {
            $this->info(sprintf('[%s/%s] %d line(s) in %s would be sent.', $channel, $name, self::countLines($path), $path));

            return true;
        }

        try {
            $destination = $resolver->destination($channel, $name);
        } catch (LogwardException $error) {
            $this->error("[{$channel}/{$name}] ".$error->getMessage());

            return false;
        }

        $stamp = gmdate('Ymd\THis\Z');
        $working = "{$path}.replaying-{$stamp}";

        if (! Quietly::run(static fn (): bool => rename($path, $working))[0]) {
            $this->error("Could not move {$path} aside to replay it.");

            return false;
        }

        [$sent, $unsent, $reason] = $this->send($working, $destination, $path);

        if ($this->option('delete-after')) {
            Quietly::run(static fn (): bool => unlink($working));
            $kept = '';
        } else {
            Quietly::run(static fn (): bool => rename($working, "{$path}.replayed-{$stamp}"));
            $kept = " The original is kept as {$path}.replayed-{$stamp}.";
        }

        $this->info("[{$channel}/{$name}] sent {$sent} line(s).{$kept}");

        if ($unsent > 0) {
            $this->error("[{$channel}/{$name}] {$unsent} line(s) could not be sent ({$reason}). They are back in {$path} for the next replay.");

            return false;
        }

        return true;
    }

    /**
     * @return array{0: int, 1: int, 2: string|null} Lines sent, lines put back, and why sending stopped.
     */
    private function send(string $working, Destination $destination, string $fallbackPath): array
    {
        $input = fopen($working, 'rb');

        if ($input === false) {
            return [0, 0, 'could not read the file'];
        }

        $sent = 0;
        $chunk = [];

        try {
            while (true) {
                $line = fgets($input);

                if ($line !== false && trim($line) !== '') {
                    $chunk[] = str_ends_with($line, "\n") ? $line : $line."\n";
                }

                if (count($chunk) < self::CHUNK && $line !== false) {
                    continue;
                }

                if ($chunk !== []) {
                    try {
                        $destination->send($chunk);
                        $sent += count($chunk);
                    } catch (DestinationException $error) {
                        $failed = $error->failedLines() ?? $chunk;
                        $sent += count($chunk) - count($failed);

                        return [$sent, $this->putBack($fallbackPath, $failed, $input), $error->getMessage()];
                    }

                    $chunk = [];
                }

                if ($line === false) {
                    return [$sent, 0, null];
                }
            }
        } finally {
            fclose($input);
        }
    }

    /**
     * Append the failed lines and everything not yet read to the fallback
     * file, under the same lock the fallback writer uses.
     *
     * @param  list<string>  $failed
     * @param  resource  $input
     */
    private function putBack(string $path, array $failed, $input): int
    {
        $rest = [];

        while (($line = fgets($input)) !== false) {
            if (trim($line) !== '') {
                $rest[] = str_ends_with($line, "\n") ? $line : $line."\n";
            }
        }

        $lines = [...$failed, ...$rest];
        $payload = implode('', $lines);
        [$written] = Quietly::run(static fn (): int|false => file_put_contents($path, $payload, FILE_APPEND | LOCK_EX));

        if ($written !== strlen($payload)) {
            $this->error("Could not write unsent lines back to {$path}; the replayed copy is kept so nothing is lost.");
            $this->input->setOption('delete-after', false);
        }

        return count($lines);
    }

    private static function countLines(string $path): int
    {
        $handle = fopen($path, 'rb');
        $count = 0;

        if ($handle === false) {
            return 0;
        }

        while (($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $count++;
            }
        }

        fclose($handle);

        return $count;
    }
}
