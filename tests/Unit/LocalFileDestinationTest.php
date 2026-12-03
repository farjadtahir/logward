<?php

declare(strict_types=1);

use Logward\Destinations\FileRotation;
use Logward\Destinations\LocalFileDestination;
use Logward\Exceptions\ConfigurationException;
use Logward\Exceptions\DestinationException;

it('appends batches to the file and creates missing directories', function (): void {
    $path = logwardTempDir().'/nested/dir/app.log';
    $destination = new LocalFileDestination('local', $path, FileRotation::None);

    $destination->send(["one\n", "two\n"]);
    $destination->send(["three\n"]);
    $destination->close();

    expect(file_get_contents($path))->toBe("one\ntwo\nthree\n");
});

it('sets the configured permission on new files', function (): void {
    $path = logwardTempDir().'/app.log';
    $destination = new LocalFileDestination('local', $path, FileRotation::None, filePermission: 0600);

    $destination->send(["line\n"]);

    expect(fileperms($path) & 0777)->toBe(0600);
});

it('writes daily files named by UTC date', function (): void {
    $dir = logwardTempDir();
    $destination = new LocalFileDestination('local', $dir.'/app.log', FileRotation::Daily);

    $destination->send(["line\n"]);

    expect($destination->currentPath())->toBe($dir.'/app-'.gmdate('Y-m-d').'.log')
        ->and(file_get_contents($destination->currentPath()))->toBe("line\n");
});

it('prunes daily files beyond the retention window', function (): void {
    $dir = logwardTempDir();

    foreach (['2026-01-01', '2026-01-02', '2026-01-03', '2026-01-04'] as $date) {
        touch("{$dir}/app-{$date}.log");
    }
    touch("{$dir}/unrelated.log");

    (new LocalFileDestination('local', $dir.'/app.log', FileRotation::Daily, retentionDays: 2))->send(["line\n"]);

    $remaining = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    sort($remaining);

    expect($remaining)->toBe(['app-2026-01-04.log', 'app-'.gmdate('Y-m-d').'.log', 'unrelated.log']);
});

it('throws a DestinationException when the file cannot be opened', function (): void {
    $dir = logwardTempDir();
    file_put_contents($dir.'/blocker', 'not a directory');

    $destination = new LocalFileDestination('local', $dir.'/blocker/app.log', FileRotation::None);

    expect(fn () => $destination->send(["line\n"]))->toThrow(DestinationException::class);
});

it('validates its config', function (array $config, string $message): void {
    expect(fn () => LocalFileDestination::fromConfig('local', $config))
        ->toThrow(ConfigurationException::class, $message);
})->with([
    'relative path' => [['path' => 'storage/app.log'], 'destinations.local.path'],
    'bad rotation' => [['path' => '/tmp/app.log', 'rotation' => 'hourly'], 'destinations.local.rotation'],
    'bad retention' => [['path' => '/tmp/app.log', 'retention_days' => -1], 'destinations.local.retention_days'],
    'bad permission' => [['path' => '/tmp/app.log', 'permission' => '0999'], 'destinations.local.permission'],
]);

it('accepts permissions given as strings', function (): void {
    $path = logwardTempDir().'/app.log';

    LocalFileDestination::fromConfig('local', ['path' => $path, 'rotation' => 'none', 'permission' => '0600'])
        ->send(["line\n"]);

    expect(fileperms($path) & 0777)->toBe(0600);
});
