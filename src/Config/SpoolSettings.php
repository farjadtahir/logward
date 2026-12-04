<?php

declare(strict_types=1);

namespace Logward\Config;

use Logward\Security\KeyRing;

/**
 * Where spooled batches wait, shared by every channel in spool mode.
 */
final class SpoolSettings
{
    /**
     * @param  string  $path  Root directory; each channel and destination gets a subdirectory.
     * @param  int  $minFreeBytes  Stop spooling (and use the fallback file) when the disk has less free space.
     * @param  int  $shipBatchRecords  Most records the shipper sends in one go.
     * @param  bool  $encrypt  Encrypt batch files at rest.
     * @param  KeyRing|null  $encryptionKeys  The encryption key ring when one is configured, even with
     *                                        $encrypt off, so files written while it was on can still be read.
     */
    public function __construct(
        public readonly string $path,
        public readonly int $minFreeBytes = 512 * 1024 * 1024,
        public readonly int $shipBatchRecords = 1000,
        public readonly bool $encrypt = false,
        public readonly ?KeyRing $encryptionKeys = null,
    ) {}

    public function directory(string $channel, string $destination): string
    {
        return rtrim($this->path, '/\\').DIRECTORY_SEPARATOR.self::safe($channel).DIRECTORY_SEPARATOR.self::safe($destination);
    }

    private static function safe(string $name): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.\-]/', '_', $name);
    }
}
