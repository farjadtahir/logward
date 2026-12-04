<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Config\ChannelSettings;
use Logward\Contracts\Destination;
use Logward\Delivery\DestinationResolver;
use Logward\Exceptions\DestinationException;
use Logward\Exceptions\EncryptionException;
use Logward\Exceptions\LogwardException;
use Logward\Security\LineEncrypter;
use Logward\Support\FallbackWriter;
use Logward\Support\Quietly;
use Throwable;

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
 *
 * Encrypted fallback files ("<path>.enc") are replayed as well. Their lines
 * are decrypted only in memory, and lines that still fail are encrypted
 * again before they go back, so they never reach the disk in plain text.
 * A line that cannot be decrypted (wrong key, or altered) is moved to
 * "<path>.undecryptable" unchanged, so it cannot block the lines after it.
 */
final class ReplayCommand extends Command
{
    private const CHUNK = 500;

    /** Added to the fallback path for lines that could not be decrypted. */
    private const UNDECRYPTABLE_SUFFIX = '.undecryptable';

    /** Lines of the current file set aside because they could not be decrypted. */
    private int $setAside = 0;

    private string $setAsideReason = '';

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

        return $this->replay($resolver, $settings, $name, $path) ? self::SUCCESS : self::FAILURE;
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
                if (is_file($template) || is_file(FallbackWriter::encryptedPath($template))) {
                    $this->warn("[{$channel}] skipped: its fallback file is shared between destinations; replay it with a destination name.");
                }

                continue;
            }

            foreach (array_keys($settings->destinations) as $name) {
                $path = FallbackWriter::pathFor($template, $name);

                if (self::filesFor($path) === []) {
                    continue;
                }

                $found = true;
                $allSent = $this->replay($resolver, $settings, $name, $path) && $allSent;
            }
        }

        if (! $found) {
            $this->info('No fallback files to replay.');
        }

        return $allSent ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Replays a fallback file and its encrypted twin, whichever exist.
     *
     * @return bool Whether every line was sent.
     */
    private function replay(DestinationResolver $resolver, ChannelSettings $settings, string $name, string $path): bool
    {
        $files = self::filesFor($path);
        $channel = $settings->name;

        if ($files === []) {
            $this->info("Nothing to replay: {$path} does not exist.");

            return true;
        }

        $allSent = true;

        foreach ($files as $file => $encrypted) {
            $encrypter = null;

            if ($encrypted) {
                if ($settings->fallbackKeys === null) {
                    $this->error("[{$channel}/{$name}] {$file} is encrypted. Set LOGWARD_ENCRYPTION_KEY to replay it.");
                    $allSent = false;

                    continue;
                }

                $encrypter = new LineEncrypter($settings->fallbackKeys);
            }

            $allSent = $this->replayFile($resolver, $channel, $name, $file, $encrypter) && $allSent;
        }

        return $allSent;
    }

    /**
     * The files to replay for a fallback path, mapped to whether they are
     * encrypted. A path that already ends in ".enc" stands for itself.
     *
     * @return array<string, bool>
     */
    private static function filesFor(string $path): array
    {
        if (str_ends_with($path, FallbackWriter::ENCRYPTED_SUFFIX)) {
            return is_file($path) ? [$path => true] : [];
        }

        $files = [];

        foreach ([$path => false, FallbackWriter::encryptedPath($path) => true] as $file => $encrypted) {
            if (is_file($file)) {
                $files[$file] = $encrypted;
            }
        }

        return $files;
    }

    /**
     * @param  LineEncrypter|null  $encrypter  Set for an encrypted file.
     * @return bool Whether every line was sent.
     */
    private function replayFile(DestinationResolver $resolver, string $channel, string $name, string $path, ?LineEncrypter $encrypter): bool
    {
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

        [$sent, $unsent, $reason, $setAside] = $this->send($working, $destination, $path, $encrypter);

        if ($this->option('delete-after')) {
            Quietly::run(static fn (): bool => unlink($working));
            $kept = '';
        } else {
            Quietly::run(static fn (): bool => rename($working, "{$path}.replayed-{$stamp}"));
            $kept = " The original is kept as {$path}.replayed-{$stamp}.";
        }

        $this->info("[{$channel}/{$name}] sent {$sent} line(s).{$kept}");

        if ($setAside > 0) {
            $this->error(sprintf(
                '[%s/%s] %d line(s) could not be decrypted (%s) and were moved to %s. Check LOGWARD_ENCRYPTION_KEY and previous_keys.',
                $channel,
                $name,
                $setAside,
                $this->setAsideReason,
                $path.self::UNDECRYPTABLE_SUFFIX,
            ));
        }

        if ($unsent > 0) {
            $this->error("[{$channel}/{$name}] {$unsent} line(s) could not be sent ({$reason}). They are back in {$path} for the next replay.");

            return false;
        }

        return $setAside === 0;
    }

    /**
     * @param  LineEncrypter|null  $encrypter  Decrypts lines read and encrypts lines put back, for an encrypted file.
     * @return array{0: int, 1: int, 2: string|null, 3: int} Lines sent, lines put back, why sending
     *                                                       stopped, and lines set aside as undecryptable.
     */
    private function send(string $working, Destination $destination, string $fallbackPath, ?LineEncrypter $encrypter): array
    {
        $this->setAside = 0;
        $input = fopen($working, 'rb');

        if ($input === false) {
            return [0, 0, 'could not read the file', 0];
        }

        $sent = 0;
        $chunk = [];

        try {
            while (true) {
                $line = fgets($input);

                if ($line !== false && trim($line) !== '') {
                    $readable = $this->readable(str_ends_with($line, "\n") ? $line : $line."\n", $encrypter, $fallbackPath);

                    if ($readable !== null) {
                        $chunk[] = $readable;
                    }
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

                        return [$sent, $this->putBack($fallbackPath, $failed, $input, $encrypter), $error->getMessage(), $this->setAside];
                    }

                    $chunk = [];
                }

                if ($line === false) {
                    return [$sent, 0, null, $this->setAside];
                }
            }
        } finally {
            fclose($input);
        }
    }

    /**
     * A line ready to send: as stored, or decrypted for an encrypted file.
     * Null when it could not be decrypted; it is then set aside, because
     * retrying cannot fix a wrong key or an altered line.
     */
    private function readable(string $line, ?LineEncrypter $encrypter, string $fallbackPath): ?string
    {
        if ($encrypter === null) {
            return $line;
        }

        try {
            return $encrypter->decrypt($line)."\n";
        } catch (EncryptionException $error) {
            $this->setAside++;
            $this->setAsideReason = $error->getMessage();
            [$written] = Quietly::run(static fn (): int|false => file_put_contents($fallbackPath.self::UNDECRYPTABLE_SUFFIX, $line, FILE_APPEND | LOCK_EX));

            if ($written !== strlen($line)) {
                // Keep the replayed copy, the only other place this line exists.
                $this->input->setOption('delete-after', false);
            }

            return null;
        }
    }

    /**
     * Append the failed lines and everything not yet read to the fallback
     * file, under the same lock the fallback writer uses. Failed lines were
     * decrypted for sending, so in an encrypted file they are encrypted
     * again; lines not yet read go back exactly as stored.
     *
     * @param  list<string>  $failed  Lines that were sent and refused, as sent.
     * @param  resource  $input
     */
    private function putBack(string $path, array $failed, $input, ?LineEncrypter $encrypter): int
    {
        $rest = [];

        while (($line = fgets($input)) !== false) {
            if (trim($line) !== '') {
                $rest[] = str_ends_with($line, "\n") ? $line : $line."\n";
            }
        }

        try {
            $failed = $encrypter === null ? $failed : array_map($encrypter->transform(...), $failed);
            $lines = [...$failed, ...$rest];
            $payload = implode('', $lines);
            [$written] = Quietly::run(static fn (): int|false => file_put_contents($path, $payload, FILE_APPEND | LOCK_EX));
        } catch (Throwable) {
            $lines = [...$failed, ...$rest];
            $payload = '';
            $written = false;
        }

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
