<?php

declare(strict_types=1);

namespace Logward\Console;

use Illuminate\Console\Command;
use Logward\Security\KeyRing;

/**
 * Prints a new random key for log encryption or the hash chain.
 *
 * It prints rather than editing .env, because keys usually belong in a
 * secret store and the right place differs between projects.
 */
final class GenerateKeyCommand extends Command
{
    protected $signature = 'logward:key
        {--type=encryption : Which key to create: encryption or integrity}
        {--id= : Key id to label the key with, for example k2 when rotating}';

    protected $description = 'Generate a Logward encryption or integrity key';

    public function handle(): int
    {
        $type = $this->option('type');

        if ($type !== 'encryption' && $type !== 'integrity') {
            $this->error('The --type option must be "encryption" or "integrity".');

            return self::FAILURE;
        }

        $id = $this->option('id');
        $prefix = 'LOGWARD_'.strtoupper($type);

        $this->line("{$prefix}_KEY=".KeyRing::generate());

        if (is_string($id) && $id !== '') {
            $this->line("{$prefix}_KEY_ID={$id}");
        }

        $this->newLine();
        $this->comment('Store this key safely. Lost encryption keys mean unreadable logs.');
        $this->comment("To rotate, move the old key into {$prefix}_PREVIOUS_KEYS as \"oldid:base64:...\" and set a new id.");

        return self::SUCCESS;
    }
}
