<?php

declare(strict_types=1);

namespace Logward\Destinations;

use Logward\Contracts\Destination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;
use Logward\Support\ConfigReader;
use Logward\Support\Quietly;

/**
 * Appends formatted lines to a file on local disk.
 *
 * Performance choices:
 *  - One file handle is opened lazily and reused for every batch, instead of
 *    opening the file per record like file_put_contents would.
 *  - A whole batch is written with a single fwrite inside one lock.
 *  - The daily file name is worked out once per batch, not per record, and
 *    old files are only pruned when the day changes.
 *
 * Files are opened in append mode, so several processes can share one file;
 * the optional exclusive lock stops large batches from interleaving.
 */
final class LocalFileDestination implements Destination
{
    /** @var resource|null */
    private $handle = null;

    /** Path the current handle points to, used to detect a day change. */
    private ?string $openPath = null;

    private readonly string $directory;

    private readonly string $baseName;

    private readonly string $extension;

    public function __construct(
        private readonly string $name,
        private readonly string $path,
        private readonly FileRotation $rotation = FileRotation::Daily,
        private readonly int $retentionDays = 14,
        private readonly int $filePermission = 0640,
        private readonly bool $locking = true,
        private readonly int $directoryPermission = 0775,
    ) {
        $info = pathinfo($path);
        $this->directory = $info['dirname'] ?? '.';
        $this->baseName = $info['filename'];
        $this->extension = isset($info['extension']) ? '.'.$info['extension'] : '';
    }

    /**
     * Build the destination from its entry under "destinations".
     *
     * @param  array<string, mixed>  $config
     *
     * @throws ConfigurationException
     */
    public static function fromConfig(string $name, array $config): self
    {
        $prefix = "destinations.{$name}";
        (new ConfigReader($config, $prefix))->onlyKeys([...DestinationRegistry::COMMON_KEYS, 'path', 'rotation', 'retention_days', 'permission', 'locking']);
        $path = $config['path'] ?? null;

        if (! is_string($path) || ! self::isAbsolutePath($path) || str_contains($path, "\0")) {
            throw ConfigurationException::invalidValue("{$prefix}.path", 'an absolute file path', $path);
        }

        $rotationValue = $config['rotation'] ?? FileRotation::Daily->value;
        $rotation = is_string($rotationValue) ? FileRotation::tryFrom($rotationValue) : null;

        if ($rotation === null) {
            throw ConfigurationException::invalidValue("{$prefix}.rotation", 'either none or daily', $rotationValue);
        }

        $retention = $config['retention_days'] ?? 14;

        if (! is_int($retention) || $retention < 0) {
            throw ConfigurationException::invalidValue("{$prefix}.retention_days", 'an integer of 0 or more (0 keeps every file)', $retention);
        }

        $locking = $config['locking'] ?? true;

        if (! is_bool($locking)) {
            throw ConfigurationException::invalidValue("{$prefix}.locking", 'true or false', $locking);
        }

        return new self(
            name: $name,
            path: $path,
            rotation: $rotation,
            retentionDays: $retention,
            filePermission: self::permission($config['permission'] ?? 0640, "{$prefix}.permission"),
            locking: $locking,
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    public function send(array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $handle = $this->handle();
        $payload = implode('', $lines);

        if ($this->locking && ! flock($handle, LOCK_EX)) {
            throw DestinationException::deliveryFailed($this->name, 'could not lock '.$this->openPath, retryable: true);
        }

        try {
            $this->writeAll($handle, $payload);
        } finally {
            if ($this->locking) {
                flock($handle, LOCK_UN);
            }
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }

        $this->handle = null;
        $this->openPath = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /**
     * The file a batch written right now should go to.
     */
    public function currentPath(): string
    {
        if ($this->rotation === FileRotation::None) {
            return $this->path;
        }

        return $this->datedPath(gmdate('Y-m-d'));
    }

    /**
     * @return resource
     *
     * @throws DestinationException
     */
    private function handle()
    {
        $target = $this->currentPath();

        if ($this->handle !== null && $this->openPath === $target) {
            return $this->handle;
        }

        $this->close();
        $this->ensureDirectory();

        $isNew = ! is_file($target);
        [$handle, $warning] = Quietly::run(static fn () => fopen($target, 'ab'));

        if (! is_resource($handle)) {
            throw DestinationException::deliveryFailed($this->name, "could not open {$target}: ".($warning ?? 'unknown error'));
        }

        if ($isNew) {
            Quietly::run(fn (): bool => chmod($target, $this->filePermission));
        }

        $this->handle = $handle;
        $this->openPath = $target;

        if ($this->rotation === FileRotation::Daily) {
            $this->pruneOldFiles();
        }

        return $handle;
    }

    /**
     * fwrite may write fewer bytes than asked (full pipes, network mounts),
     * so keep writing until the whole payload is out or a write fails.
     *
     * @param  resource  $handle
     */
    private function writeAll($handle, string $payload): void
    {
        $length = strlen($payload);
        $offset = 0;

        while ($offset < $length) {
            $chunk = $offset === 0 ? $payload : substr($payload, $offset);
            [$written, $warning] = Quietly::run(static fn (): int|false => fwrite($handle, $chunk));

            if ($written === false || $written === 0) {
                // The handle may be broken (disk removed, file deleted); reopen next time.
                $path = $this->openPath;
                $this->close();

                throw DestinationException::deliveryFailed(
                    $this->name,
                    "could not write to {$path}: ".($warning ?? 'no bytes written'),
                    retryable: true,
                );
            }

            $offset += $written;
        }
    }

    private function ensureDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        [$created, $warning] = Quietly::run(fn (): bool => mkdir($this->directory, $this->directoryPermission, true));

        // Another process may have created it between the check and mkdir.
        if (! $created && ! is_dir($this->directory)) {
            throw DestinationException::deliveryFailed(
                $this->name,
                "could not create directory {$this->directory}: ".($warning ?? 'unknown error'),
            );
        }
    }

    /**
     * Delete dated files beyond the retention window. Runs only when a new
     * day's file is opened, so the directory scan cost is paid once a day.
     */
    private function pruneOldFiles(): void
    {
        if ($this->retentionDays === 0) {
            return;
        }

        [$entries] = Quietly::run(fn (): array|false => scandir($this->directory, SCANDIR_SORT_DESCENDING));

        if (! is_array($entries)) {
            return;
        }

        $pattern = '/^'.preg_quote($this->baseName, '/').'-\d{4}-\d{2}-\d{2}'.preg_quote($this->extension, '/').'$/';
        $dated = array_values(array_filter($entries, static fn (string $entry): bool => preg_match($pattern, $entry) === 1));

        // Names sort by date because the date is zero padded, newest first.
        foreach (array_slice($dated, $this->retentionDays) as $old) {
            Quietly::run(fn (): bool => unlink($this->directory.DIRECTORY_SEPARATOR.$old));
        }
    }

    private function datedPath(string $date): string
    {
        return $this->directory.DIRECTORY_SEPARATOR.$this->baseName.'-'.$date.$this->extension;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\\\')
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * Accepts 0640 as an int or "0640" as a string, since env() always gives strings.
     */
    private static function permission(mixed $value, string $path): int
    {
        if (is_string($value) && preg_match('/^0?[0-7]{3}$/', $value) === 1) {
            $value = (int) octdec($value);
        }

        if (! is_int($value) || $value < 0 || $value > 0777) {
            throw ConfigurationException::invalidValue($path, 'an octal permission such as 0640', $value);
        }

        return $value;
    }
}
