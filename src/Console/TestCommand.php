<?php

declare(strict_types=1);

namespace Logward\Console;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Console\Command;
use Logward\Delivery\DestinationResolver;
use Logward\Formatters\JsonLinesFormatter;
use Logward\Security\DestinationSecurity;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Sends one test record straight to every destination of a channel and
 * reports each result, so setup problems show up immediately instead of
 * in the fallback file later.
 *
 * Buffers, the queue and the spool are skipped on purpose: this checks the
 * destination itself. Encryption and the hash chain are applied as usual.
 */
final class TestCommand extends Command
{
    protected $signature = 'logward:test {channel=production : The channel to test, as named under "channels"}';

    protected $description = 'Send a test record to every destination of a Logward channel';

    public function handle(DestinationResolver $resolver): int
    {
        $channel = $this->argument('channel');

        if (! is_string($channel) || $channel === '') {
            $this->error('Give a channel name.');

            return self::FAILURE;
        }

        try {
            $settings = $resolver->settings($channel);
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $record = new LogRecord(
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            $channel,
            Level::Info,
            'Logward test record from logward:test',
            ['logward' => 'test'],
        );

        $line = (new JsonLinesFormatter)->format($record);
        $failures = 0;

        foreach (array_keys($settings->destinations) as $name) {
            try {
                $sealed = $line;

                foreach (($settings->security[$name] ?? new DestinationSecurity)->transformers() as $transformer) {
                    $sealed = $transformer->transform($sealed);
                }

                $resolver->destination($channel, $name)->send([$sealed]);
                $this->info("  OK      {$name}");
            } catch (Throwable $error) {
                $failures++;
                $this->error("  FAILED  {$name}: ".$error->getMessage());
            }
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
