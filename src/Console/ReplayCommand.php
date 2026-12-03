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
 * Sends the lines in a fallback file to their destination again.
 *
 * The file is first renamed, so new failures go to a fresh fallback file
 * while the replay runs. Nothing is deleted: the original is kept as
 * "*.replayed-<time>", and any lines that still fail are written to
 * "*.unsent-<time>", ready to replay again later.
 */
final class ReplayCommand extends Command
{
    private const CHUNK = 500;

    protected $signature = 'logward:replay
        {destination : The destination to send to, as named under "destinations"}
        {--channel=production : The channel the destination belongs to}
        {--file= : Replay this file instead of the destination\'s fallback file}
        {--dry-run : Only count the lines}';

    protected $description = 'Send a Logward fallback file to its destination again';

    public function handle(DestinationResolver $resolver): int
    {
        $name = $this->argument('destination');
        $channel = $this->option('channel');

        if (! is_string($name) || $name === '' || ! is_string($channel) || $channel === '') {
            $this->error('Give a destination name and a channel.');

            return self::FAILURE;
        }

        try {
            $settings = $resolver->settings($channel);
            $destination = $resolver->destination($channel, $name);
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $file = $this->option('file');
        $path = is_string($file) && $file !== ''
            ? $file
            : ($settings->fallbackPath === null ? null : FallbackWriter::pathFor($settings->fallbackPath, $name));

        if ($path === null) {
            $this->error("Channel \"{$channel}\" has no fallback file. Use --file.");

            return self::FAILURE;
        }

        if (! is_file($path)) {
            $this->info("Nothing to replay: {$path} does not exist.");

            return self::SUCCESS;
        }

        if ($settings->fallbackPath !== null && ! str_contains($settings->fallbackPath, FallbackWriter::DESTINATION_PLACEHOLDER) && ! is_string($file)) {
            $this->warn('This channel shares one fallback file between destinations; lines meant for other destinations will be sent too.');
        }

        if ($this->option('dry-run')) {
            $this->info(sprintf('%d line(s) in %s would be sent to "%s".', $this->countLines($path), $path, $name));

            return self::SUCCESS;
        }

        $stamp = gmdate('Ymd\THis\Z');
        $working = "{$path}.replaying-{$stamp}";

        if (! Quietly::run(static fn (): bool => rename($path, $working))[0]) {
            $this->error("Could not move {$path} aside to replay it.");

            return self::FAILURE;
        }

        [$sent, $unsent, $reason] = $this->send($working, $destination, "{$path}.unsent-{$stamp}");

        Quietly::run(static fn (): bool => rename($working, "{$path}.replayed-{$stamp}"));

        $this->info("Sent {$sent} line(s) to \"{$name}\". The original is kept as {$path}.replayed-{$stamp}.");

        if ($unsent > 0) {
            $this->error("{$unsent} line(s) could not be sent ({$reason}). They are in {$path}.unsent-{$stamp}; replay it with --file.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: int, 2: string|null} Lines sent, lines unsent, and why sending stopped.
     */
    private function send(string $working, Destination $destination, string $unsentPath): array
    {
        $input = fopen($working, 'rb');

        if ($input === false) {
            return [0, $this->countLines($working), 'could not read the file'];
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
                        $unsent = $this->writeUnsent($unsentPath, $failed, $input);

                        return [$sent, $unsent, $error->getMessage()];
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
     * Write the failed lines and everything not yet read.
     *
     * @param  list<string>  $failed
     * @param  resource  $input
     */
    private function writeUnsent(string $path, array $failed, $input): int
    {
        $output = fopen($path, 'xb');

        if ($output === false) {
            return count($failed);
        }

        $count = count($failed);
        fwrite($output, implode('', $failed));

        while (($line = fgets($input)) !== false) {
            if (trim($line) !== '') {
                fwrite($output, $line);
                $count++;
            }
        }

        fclose($output);

        return $count;
    }

    private function countLines(string $path): int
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
