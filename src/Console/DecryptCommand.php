<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Logward\Exceptions\LogwardException;
use Logward\Security\HashChain;
use Logward\Security\KeyRing;
use Logward\Security\LineEncrypter;
use Logward\Support\Quietly;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Turns an encrypted Logward file back into plain JSON Lines.
 *
 * The file is streamed line by line, so memory stays flat however large it
 * is. Lines that are not encrypted are copied as they are, and hash chain
 * fields are removed because they only make sense in the original file.
 */
final class DecryptCommand extends Command
{
    /** Stop printing per line errors after this many; the total is still reported. */
    private const MAX_ERRORS_SHOWN = 20;

    protected $signature = 'logward:decrypt
        {path : The encrypted log file}
        {--output= : Write to this new file instead of the screen}';

    protected $description = 'Decrypt a Logward log file';

    public function handle(Repository $config): int
    {
        try {
            $keys = KeyRing::fromConfig($this->section($config), 'security.encryption');
        } catch (LogwardException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        if ($keys === null) {
            $this->error('No encryption key is configured. Set LOGWARD_ENCRYPTION_KEY.');

            return self::FAILURE;
        }

        $path = $this->argument('path');

        if (! is_string($path) || $path === '') {
            $this->error('Give the path of the file to decrypt.');

            return self::FAILURE;
        }

        [$input, $warning] = Quietly::run(static fn () => fopen($path, 'rb'));

        if (! is_resource($input)) {
            $this->error("Cannot open {$path}: ".($warning ?? 'unknown error'));

            return self::FAILURE;
        }

        $target = $this->option('output');
        $file = null;

        if (is_string($target) && $target !== '') {
            $file = $this->createOutputFile($target);

            if ($file === null) {
                fclose($input);

                return self::FAILURE;
            }
        }

        $encrypter = new LineEncrypter($keys);
        $lineNumber = 0;
        $failures = 0;

        while (($line = fgets($input)) !== false) {
            $lineNumber++;

            if (trim($line) === '') {
                continue;
            }

            $record = HashChain::split($line)['record'];

            try {
                $plain = LineEncrypter::isEncrypted($record) ? $encrypter->decrypt($record) : $record;
            } catch (LogwardException $error) {
                if (++$failures <= self::MAX_ERRORS_SHOWN) {
                    $this->error("Line {$lineNumber}: ".$error->getMessage());
                }

                continue;
            }

            if ($file !== null) {
                fwrite($file, $plain."\n");
            } else {
                // Raw, so text such as "<error>" inside a log line is not read as console markup.
                $this->output->writeln($plain, OutputInterface::OUTPUT_RAW);
            }
        }

        fclose($input);

        if ($file !== null) {
            fclose($file);
        }

        if ($failures > 0) {
            $this->error("{$failures} line(s) could not be decrypted.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return resource|null
     */
    private function createOutputFile(string $target)
    {
        // "x" refuses to overwrite an existing file, so a typo cannot destroy data.
        [$handle, $warning] = Quietly::run(static fn () => fopen($target, 'xb'));

        if (! is_resource($handle)) {
            $this->error("Cannot create {$target} (it may already exist): ".($warning ?? 'unknown error'));

            return null;
        }

        // The output is plain text again, so only the owner should read it.
        Quietly::run(static fn (): bool => chmod($target, 0600));

        return $handle;
    }

    /**
     * @return array<mixed>
     */
    private function section(Repository $config): array
    {
        $section = $config->get('logward.security.encryption', []);

        return is_array($section) ? $section : [];
    }
}
