<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Logward\Exceptions\LogwardException;
use Logward\Security\ChainVerifier;
use Logward\Security\KeyRing;
use Logward\Support\Quietly;

/**
 * Checks the hash chain of one or more Logward files and fails on tampering.
 *
 * Exits with a non zero status when a problem is found, so it can run in a
 * scheduled task or an audit pipeline.
 */
final class VerifyCommand extends Command
{
    protected $signature = 'logward:verify
        {paths* : Log files in date order; include the fallback file for a complete check}
        {--allow-unchained : Do not fail on lines without chain fields}';

    protected $description = 'Verify the hash chain of Logward log files';

    public function handle(Repository $config): int
    {
        $section = $config->get('logward.security.integrity', []);

        try {
            $keys = KeyRing::fromConfig(is_array($section) ? $section : [], 'security.integrity');
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if ($keys === null) {
            $this->error('No integrity key is configured. Set LOGWARD_INTEGRITY_KEY.');

            return self::FAILURE;
        }

        $verifier = new ChainVerifier($keys);
        $paths = $this->argument('paths');

        foreach (is_array($paths) ? $paths : [] as $path) {
            if (! is_string($path) || ! $this->feed($verifier, $path)) {
                return self::FAILURE;
            }
        }

        $report = $verifier->report();
        $allowUnchained = (bool) $this->option('allow-unchained');

        $this->table(['Lines', 'Streams', 'Unchained', 'Problems'], [[
            $report->records,
            $report->streams,
            $report->unchained,
            count($report->problems),
        ]]);

        foreach ($report->notes as $note) {
            $this->comment($note);
        }

        foreach ($report->problems as $problem) {
            $this->error($problem);
        }

        if ($report->unchained > 0 && ! $allowUnchained) {
            $this->error("{$report->unchained} line(s) have no chain fields. Use --allow-unchained if that is expected.");
        }

        if (! $report->passed($allowUnchained)) {
            return self::FAILURE;
        }

        $this->info('Chain verified. No tampering detected.');

        return self::SUCCESS;
    }

    private function feed(ChainVerifier $verifier, string $path): bool
    {
        [$handle, $warning] = Quietly::run(static fn () => fopen($path, 'rb'));

        if (! is_resource($handle)) {
            $this->error("Cannot open {$path}: ".($warning ?? 'unknown error'));

            return false;
        }

        $name = basename($path);
        $lineNumber = 0;

        while (($line = fgets($handle)) !== false) {
            $verifier->check($line, $name.':'.++$lineNumber);
        }

        fclose($handle);

        return true;
    }
}
