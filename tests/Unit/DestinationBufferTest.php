<?php

declare(strict_types=1);

use Logward\Config\BufferSettings;
use Logward\Handlers\DestinationBuffer;
use Logward\Support\FallbackWriter;
use Logward\Tests\Fakes\FakeDestination;

it('sends one batch when the record limit is reached', function (): void {
    $destination = new FakeDestination;
    $buffer = new DestinationBuffer($destination, new BufferSettings(3, 1_000_000, 0), new FallbackWriter(null, fn () => null));

    $buffer->add("a\n");
    $buffer->add("b\n");
    expect($destination->batches)->toBe([]);

    $buffer->add("c\n");
    expect($destination->batches)->toBe([["a\n", "b\n", "c\n"]])
        ->and($buffer->pendingCount())->toBe(0);
});

it('flushes when the byte limit is reached', function (): void {
    $destination = new FakeDestination;
    $buffer = new DestinationBuffer($destination, new BufferSettings(1000, 10, 0), new FallbackWriter(null, fn () => null));

    $buffer->add("12345\n");
    $buffer->add("67890\n");

    expect($destination->batches)->toHaveCount(1);
});

it('flushes the remainder and closes the destination on close', function (): void {
    $destination = new FakeDestination;
    $buffer = new DestinationBuffer($destination, new BufferSettings(100, 1_000_000, 0), new FallbackWriter(null, fn () => null));

    $buffer->add("a\n");
    $buffer->close();

    expect($destination->lines())->toBe(["a\n"])
        ->and($destination->closed)->toBe(1);
});

it('moves failed batches to the fallback file without throwing', function (): void {
    $fallbackPath = logwardTempDir().'/fallback.log';
    $notices = [];

    $destination = new FakeDestination('cloud');
    $destination->failing = true;

    $fallback = new FallbackWriter($fallbackPath, function (string $message) use (&$notices): void {
        $notices[] = $message;
    });

    $buffer = new DestinationBuffer($destination, new BufferSettings(2, 1_000_000, 0), $fallback);
    $buffer->add("a\n");
    $buffer->add("b\n");

    expect(file_get_contents($fallbackPath))->toBe("a\nb\n")
        ->and($notices)->toHaveCount(1)
        ->and($notices[0])->toContain('destination "cloud" failed')->toContain('written to');
});

it('rate limits fallback notices', function (): void {
    $notices = [];
    $fallback = new FallbackWriter(null, function (string $message) use (&$notices): void {
        $notices[] = $message;
    });

    foreach (range(1, 50) as $ignored) {
        $fallback->write(["x\n"], 'cloud', new RuntimeException('down'));
    }

    expect($notices)->toHaveCount(1)
        ->and($notices[0])->toContain('dropped');
});

it('applies transformers before buffering so the fallback keeps them', function (): void {
    $fallbackPath = logwardTempDir().'/fallback.log';
    $destination = new FakeDestination('cloud');
    $destination->failing = true;

    $buffer = new DestinationBuffer(
        $destination,
        new BufferSettings(1, 1_000_000, 0),
        new FallbackWriter($fallbackPath, fn () => null),
        [new Logward\Security\LineEncrypter(testKeyRing())],
    );

    $buffer->add('{"message":"secret value"}'."\n");

    expect(file_get_contents($fallbackPath))->toStartWith('{"_enc":')
        ->not->toContain('secret value');
});

it('drops a record instead of writing it untransformed when a transformer fails', function (): void {
    $notices = [];
    $destination = new FakeDestination;

    $failing = new class implements Logward\Contracts\LineTransformer
    {
        public function transform(string $line): string
        {
            throw Logward\Exceptions\EncryptionException::encryptFailed('simulated');
        }
    };

    $buffer = new DestinationBuffer(
        $destination,
        new BufferSettings(1, 1_000_000, 0),
        new FallbackWriter(null, function (string $message) use (&$notices): void {
            $notices[] = $message;
        }),
        [$failing],
    );

    $buffer->add('{"message":"secret value"}'."\n");
    $buffer->flush();

    expect($destination->lines())->toBe([])
        ->and($notices[0])->toContain('could not encrypt');
});

it('sends only undelivered lines to the fallback after a partial failure', function (): void {
    $fallbackPath = logwardTempDir().'/fallback.log';

    $destination = new class implements Logward\Contracts\Destination
    {
        public function name(): string
        {
            return 'partial';
        }

        public function send(array $lines): void
        {
            throw Logward\Exceptions\DestinationException::partial(
                'partial',
                array_slice($lines, 1),
                Logward\Exceptions\DestinationException::deliveryFailed('partial', 'second half failed', true),
            );
        }

        public function close(): void {}
    };

    $buffer = new DestinationBuffer($destination, new BufferSettings(3, 1_000_000, 0), new FallbackWriter($fallbackPath, fn () => null));

    $buffer->add("a\n");
    $buffer->add("b\n");
    $buffer->add("c\n");

    expect(file_get_contents($fallbackPath))->toBe("b\nc\n");
});

it('gives each destination its own fallback file when the path asks for it', function (): void {
    $directory = logwardTempDir();
    $fallback = new FallbackWriter($directory.'/fallback-{destination}.log', fn () => null);

    $fallback->write(["a\n"], 'datadog', new RuntimeException('down'));
    $fallback->write(["b\n"], 'azure/../x', new RuntimeException('down'));

    expect(file_get_contents($directory.'/fallback-datadog.log'))->toBe("a\n")
        ->and(file_get_contents($directory.'/fallback-azure_.._x.log'))->toBe("b\n");
});
