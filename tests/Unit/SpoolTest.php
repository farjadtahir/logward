<?php

declare(strict_types=1);

use Logward\Delivery\SpoolDestination;
use Logward\Delivery\SpoolShipper;
use Logward\Exceptions\DestinationException;
use Logward\Tests\Fakes\FakeDestination;

/**
 * @return list<string>
 */
function spoolLines(string $directory): array
{
    $lines = [];

    foreach (SpoolShipper::pendingFiles($directory) as $file) {
        $lines = [...$lines, ...array_map(fn (string $l): string => $l."\n", array_filter(explode("\n", (string) file_get_contents($file))))];
    }

    return $lines;
}

it('writes each batch atomically to its own file', function (): void {
    $directory = logwardTempDir().'/spool/production/datadog';
    $spool = new SpoolDestination('datadog', $directory, 0);

    $spool->send(["a\n", "b\n"]);
    $spool->send(["c\n"]);

    expect(SpoolShipper::pendingFiles($directory))->toHaveCount(2)
        ->and(glob($directory.'/*.tmp'))->toBe([])
        ->and(spoolLines($directory))->toBe(["a\n", "b\n", "c\n"])
        ->and(fileperms($directory) & 0777)->toBe(0750);
});

it('refuses to spool when the disk is nearly full', function (): void {
    $spool = new SpoolDestination('datadog', logwardTempDir().'/spool', PHP_INT_MAX);

    expect(fn () => $spool->send(["a\n"]))->toThrow(DestinationException::class, 'MB free');
});

it('ships oldest batches first and deletes them only after delivery', function (): void {
    $directory = logwardTempDir().'/spool';
    $spool = new SpoolDestination('fake', $directory, 0);
    $spool->send(["1\n", "2\n"]);
    $spool->send(["3\n"]);

    $destination = new FakeDestination;
    $result = (new SpoolShipper(1000))->shipOnce($directory, $destination);

    expect($result->sent)->toBe(3)
        ->and($destination->lines())->toBe(["1\n", "2\n", "3\n"])
        ->and(SpoolShipper::pendingFiles($directory))->toBe([]);
});

it('respects the record limit per pass', function (): void {
    $directory = logwardTempDir().'/spool';
    $spool = new SpoolDestination('fake', $directory, 0);

    foreach (range(1, 5) as $n) {
        $spool->send(["{$n}\n", "{$n}b\n"]);
    }

    $shipper = new SpoolShipper(3);
    $destination = new FakeDestination;

    expect($shipper->shipOnce($directory, $destination)->sent)->toBe(4)
        ->and(SpoolShipper::pendingFiles($directory))->toHaveCount(3);
});

it('keeps everything when the destination is down', function (): void {
    $directory = logwardTempDir().'/spool';
    (new SpoolDestination('fake', $directory, 0))->send(["a\n"]);

    $destination = new FakeDestination;
    $destination->failing = true;
    $result = (new SpoolShipper)->shipOnce($directory, $destination);

    expect($result->sent)->toBe(0)
        ->and($result->kept)->toBe(1)
        ->and($result->error)->toContain('simulated outage')
        ->and(spoolLines($directory))->toBe(["a\n"]);
});

it('keeps only the undelivered lines after a partial failure', function (): void {
    $directory = logwardTempDir().'/spool';
    $spool = new SpoolDestination('partial', $directory, 0);
    $spool->send(["a\n", "b\n"]);
    $spool->send(["c\n"]);

    $destination = new class implements Logward\Contracts\Destination
    {
        public function name(): string
        {
            return 'partial';
        }

        public function send(array $lines): void
        {
            throw DestinationException::partial('partial', array_slice($lines, 1), DestinationException::deliveryFailed('partial', 'down', true));
        }

        public function close(): void {}
    };

    $result = (new SpoolShipper)->shipOnce($directory, $destination);

    expect($result->sent)->toBe(1)
        ->and($result->kept)->toBe(2)
        ->and(spoolLines($directory))->toBe(["b\n", "c\n"]);
});

it('moves refused lines to the failed folder so they do not block the spool', function (): void {
    $directory = logwardTempDir().'/spool';
    (new SpoolDestination('strict', $directory, 0))->send(["bad\n"]);

    $destination = new class implements Logward\Contracts\Destination
    {
        public function name(): string
        {
            return 'strict';
        }

        public function send(array $lines): void
        {
            throw DestinationException::deliveryFailed('strict', 'HTTP 400 malformed', status: 400, rejected: true);
        }

        public function close(): void {}
    };

    $result = (new SpoolShipper)->shipOnce($directory, $destination);

    expect($result->deadLettered)->toBe(1)
        ->and(SpoolShipper::pendingFiles($directory))->toBe([])
        ->and(spoolLines($directory.'/'.SpoolShipper::FAILED_DIRECTORY))->toBe(["bad\n"]);
});

it('does nothing for an empty or missing spool', function (): void {
    expect((new SpoolShipper)->shipOnce(logwardTempDir().'/missing', new FakeDestination)->isIdle())->toBeTrue();
});

it('encrypts spool files at rest and ships them decrypted', function (): void {
    $directory = logwardTempDir().'/spool';
    $encrypter = new Logward\Security\LineEncrypter(testKeyRing());

    (new SpoolDestination('fake', $directory, 0, $encrypter))->send(['{"message":"card for jane@example.com"}'."\n"]);

    $files = SpoolShipper::pendingFiles($directory);

    expect($files)->toHaveCount(1)
        ->and($files[0])->toEndWith('.batch.enc')
        ->and(file_get_contents($files[0]))->toStartWith('{"_enc":')->not->toContain('jane');

    $destination = new FakeDestination;
    $result = (new SpoolShipper(1000, $encrypter, true))->shipOnce($directory, $destination);

    expect($result->sent)->toBe(1)
        ->and($destination->lines())->toBe(['{"message":"card for jane@example.com"}'."\n"])
        ->and(SpoolShipper::pendingFiles($directory))->toBe([]);
});

it('ships plain and encrypted files together, oldest first', function (): void {
    $directory = logwardTempDir().'/spool';
    $encrypter = new Logward\Security\LineEncrypter(testKeyRing());

    (new SpoolDestination('fake', $directory, 0))->send(["1\n"]);
    usleep(10);
    (new SpoolDestination('fake', $directory, 0, $encrypter))->send(['{"n":2}'."\n"]);
    usleep(10);
    (new SpoolDestination('fake', $directory, 0))->send(["3\n"]);

    $destination = new FakeDestination;
    (new SpoolShipper(1000, $encrypter))->shipOnce($directory, $destination);

    expect($destination->lines())->toBe(["1\n", '{"n":2}'."\n", "3\n"]);
});

it('keeps refused and leftover lines encrypted while spool encryption is on', function (): void {
    $directory = logwardTempDir().'/spool';
    $encrypter = new Logward\Security\LineEncrypter(testKeyRing());
    (new SpoolDestination('strict', $directory, 0, $encrypter))->send(['{"secret":"value"}'."\n"]);

    $destination = new class implements Logward\Contracts\Destination
    {
        public function name(): string
        {
            return 'strict';
        }

        public function send(array $lines): void
        {
            throw DestinationException::deliveryFailed('strict', 'HTTP 400', status: 400, rejected: true);
        }

        public function close(): void {}
    };

    (new SpoolShipper(1000, $encrypter, true))->shipOnce($directory, $destination);

    $failed = SpoolShipper::pendingFiles($directory.'/'.SpoolShipper::FAILED_DIRECTORY);

    expect($failed)->toHaveCount(1)
        ->and($failed[0])->toEndWith('.batch.enc')
        ->and(file_get_contents($failed[0]))->not->toContain('value');
});

it('waits on encrypted files when no key is configured, after sending plain ones', function (): void {
    $directory = logwardTempDir().'/spool';
    (new SpoolDestination('fake', $directory, 0))->send(["plain\n"]);
    usleep(10);
    (new SpoolDestination('fake', $directory, 0, new Logward\Security\LineEncrypter(testKeyRing())))->send(['{"n":1}'."\n"]);

    $destination = new FakeDestination;
    $shipper = new SpoolShipper;

    expect($shipper->shipOnce($directory, $destination)->sent)->toBe(1)
        ->and($destination->lines())->toBe(["plain\n"]);

    $waiting = $shipper->shipOnce($directory, $destination);

    expect($waiting->error)->toContain('no encryption key')
        ->and(SpoolShipper::pendingFiles($directory))->toHaveCount(1);
});

it('sets aside an encrypted file that cannot be decrypted', function (): void {
    $directory = logwardTempDir().'/spool';
    (new SpoolDestination('fake', $directory, 0, new Logward\Security\LineEncrypter(testKeyRing('k1', 'a'))))->send(['{"n":1}'."\n"]);

    $result = (new SpoolShipper(1000, new Logward\Security\LineEncrypter(testKeyRing('k1', 'z'))))->shipOnce($directory, new FakeDestination);

    expect($result->deadLettered)->toBe(1)
        ->and(SpoolShipper::pendingFiles($directory))->toBe([])
        ->and(SpoolShipper::pendingFiles($directory.'/'.SpoolShipper::FAILED_DIRECTORY))->toHaveCount(1);
});

it('lists the spool once and still picks up files written later', function (): void {
    $directory = logwardTempDir().'/spool';
    $spool = new SpoolDestination('fake', $directory, 0);

    foreach (range(1, 3) as $n) {
        $spool->send(["{$n}\n"]);
    }

    $shipper = new SpoolShipper(1);
    $destination = new FakeDestination;

    $shipper->shipOnce($directory, $destination);
    $spool->send(["late\n"]);
    $shipper->shipOnce($directory, $destination);
    $shipper->shipOnce($directory, $destination);
    $shipper->shipOnce($directory, $destination);

    expect($destination->lines())->toBe(["1\n", "2\n", "3\n", "late\n"]);
});

it('skips files another shipper already sent', function (): void {
    $directory = logwardTempDir().'/spool';
    $spool = new SpoolDestination('fake', $directory, 0);
    $spool->send(["1\n"]);
    $spool->send(["2\n"]);

    $shipper = new SpoolShipper(1);
    $destination = new FakeDestination;
    $shipper->shipOnce($directory, $destination);

    // Another process takes the second file.
    unlink(SpoolShipper::pendingFiles($directory)[0]);

    expect($shipper->shipOnce($directory, $destination)->isIdle())->toBeTrue()
        ->and($destination->lines())->toBe(["1\n"]);
});

it('reads when a batch was written from its file name', function (): void {
    $before = microtime(true);
    $name = SpoolDestination::newFileName();

    expect(SpoolDestination::writtenAt('/spool/'.$name))->toBeGreaterThanOrEqual($before - 0.001)
        ->and(SpoolDestination::writtenAt('/spool/not-a-batch.batch'))->toBeNull();
});
