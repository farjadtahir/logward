<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Config\ChannelSettings;
use Logward\Config\DeliveryMode;
use Logward\Delivery\DestinationResolver;
use Logward\Delivery\SpoolShipper;
use Logward\Support\FallbackWriter;
use Logward\Support\Quietly;
use Throwable;

/**
 * Shows each channel's compiled settings, spool backlog and fallback files.
 * Never shows keys, secrets or tokens.
 */
final class StatusCommand extends Command
{
    protected $signature = 'logward:status';

    protected $description = 'Show Logward channels, spool backlog and fallback files';

    public function handle(DestinationResolver $resolver): int
    {
        try {
            $channels = $resolver->compiler()->channelNames();
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $rows = [];
        $backlog = [];
        $healthy = true;

        foreach ($channels as $channel) {
            try {
                $settings = $resolver->settings($channel);
            } catch (Throwable $error) {
                $rows[] = [$channel, '<error>config error</error>', $error->getMessage(), '', '', ''];
                $healthy = false;

                continue;
            }

            $rows[] = [
                $channel,
                strtolower($settings->level->getName()),
                $settings->profile->name,
                $settings->redaction === null ? 'off' : $settings->redaction->mode->value,
                $settings->delivery->value,
                $this->destinations($settings),
            ];

            $backlog = [...$backlog, ...$this->backlog($resolver, $settings)];
        }

        $this->table(['Channel', 'Level', 'Profile', 'PII', 'Delivery', 'Destinations'], $rows);

        if ($backlog !== []) {
            $this->newLine();
            $this->table(['Channel', 'Destination', 'Waiting in spool', 'Refused (failed folder)', 'Fallback file'], $backlog);
        }

        return $healthy ? self::SUCCESS : self::FAILURE;
    }

    private function destinations(ChannelSettings $settings): string
    {
        $parts = [];

        foreach ($settings->destinations as $name => $config) {
            $driver = is_string($config['driver'] ?? null) ? $config['driver'] : '?';
            $security = $settings->security[$name] ?? null;
            $flags = array_filter([
                $security?->encryption !== null ? 'encrypted' : null,
                $security?->integrity !== null ? 'chained' : null,
            ]);

            $parts[] = "{$name} ({$driver}".($flags === [] ? '' : ', '.implode(', ', $flags)).')';
        }

        return implode("\n", $parts);
    }

    /**
     * @return list<list<string>>
     */
    private function backlog(DestinationResolver $resolver, ChannelSettings $settings): array
    {
        $rows = [];

        foreach ($settings->destinations as $name => $config) {
            $waiting = '';
            $refused = '';

            if ($settings->delivery === DeliveryMode::Spool && ($config['driver'] ?? null) !== 'file') {
                $directory = $resolver->spool()->directory($settings->name, $name);
                [$files, $bytes] = $this->measure(SpoolShipper::pendingFiles($directory));
                $waiting = "{$files} batch(es), ".$this->size($bytes);
                [$refusedFiles, $refusedBytes] = $this->measure(SpoolShipper::pendingFiles($directory.DIRECTORY_SEPARATOR.SpoolShipper::FAILED_DIRECTORY));
                $refused = $refusedFiles === 0 ? 'none' : "{$refusedFiles} batch(es), ".$this->size($refusedBytes);
            }

            $fallback = '';

            if ($settings->fallbackPath !== null) {
                $path = FallbackWriter::pathFor($settings->fallbackPath, $name);
                $files = [];

                foreach ([$path, FallbackWriter::encryptedPath($path)] as $file) {
                    if (is_file($file)) {
                        $files[] = $file.' ('.$this->size((int) Quietly::run(static fn (): int|false => filesize($file))[0]).')';
                    }
                }

                $fallback = $files === [] ? 'empty' : implode(', ', $files);
            }

            if ($waiting !== '' || $fallback !== 'empty') {
                $rows[] = [$settings->name, $name, $waiting, $refused, $fallback];
            }
        }

        return $rows;
    }

    /**
     * @param  list<string>  $files
     * @return array{0: int, 1: int}
     */
    private function measure(array $files): array
    {
        $bytes = 0;

        foreach ($files as $file) {
            // A batch can be shipped between listing and measuring; count it as empty then.
            $bytes += (int) Quietly::run(static fn (): int|false => filesize($file))[0];
        }

        return [count($files), $bytes];
    }

    private function size(int $bytes): string
    {
        return match (true) {
            $bytes >= 1_048_576 => sprintf('%.1f MB', $bytes / 1_048_576),
            $bytes >= 1024 => sprintf('%.1f KB', $bytes / 1024),
            default => "{$bytes} B",
        };
    }
}
