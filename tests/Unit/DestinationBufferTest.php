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
