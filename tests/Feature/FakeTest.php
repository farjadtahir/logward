<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Logward\Facades\Logward;
use PHPUnit\Framework\ExpectationFailedException;

/**
 * A "secure" channel writing to two real files, "local" and "audit".
 *
 * @return array{local: string, audit: string}
 */
function useFakeableChannel(): array
{
    $directory = logwardTempDir();
    $paths = ['local' => $directory.'/local.log', 'audit' => $directory.'/audit.log'];

    config()->set('logward', logwardConfig($paths['local'], [
        'destinations' => ['audit' => ['driver' => 'file', 'path' => $paths['audit'], 'rotation' => 'none']],
        'channels' => ['production' => ['destinations' => ['local', 'audit']]],
    ]));
    config()->set('logging.channels.secure', ['driver' => 'logward', 'channel' => 'production', 'level' => 'info']);

    return $paths;
}

it('records what would be sent, after redaction, without touching real destinations', function (): void {
    $paths = useFakeableChannel();
    Logward::fake();

    Log::channel('secure')->info('Signed in jane@example.com', ['password' => 'hunter2']);

    Logward::assertLogged('Signed in [REDACTED]');
    Logward::assertLogged(fn (array $record): bool => $record['context']['password'] === '[REDACTED]', 'local');
    Logward::assertNeverSent('jane@example.com');
    Logward::assertNeverSent('hunter2');

    expect(is_file($paths['local']))->toBeFalse()
        ->and(is_file($paths['audit']))->toBeFalse();
});

it('counts matches and respects the channel level', function (): void {
    useFakeableChannel();
    Logward::fake();

    Log::channel('secure')->info('cache miss');
    Log::channel('secure')->info('cache miss');
    Log::channel('secure')->debug('below the level');

    Logward::assertLoggedTimes('cache miss', 2, 'local');
    Logward::assertLoggedTimes('cache miss', 4);
    Logward::assertNotLogged('below the level');
});

it('filters by destination name or channel and name', function (): void {
    useFakeableChannel();
    $fake = Logward::fake();

    Log::channel('secure')->warning('disk low');

    expect($fake->records('audit'))->toHaveCount(1)
        ->and($fake->records('production/local'))->toHaveCount(1)
        ->and($fake->records('production/missing'))->toBe([])
        ->and($fake->records())->toHaveCount(2)
        ->and($fake->records('audit')[0])->toMatchArray(['level' => 'warning', 'message' => 'disk low', 'channel' => 'production']);
});

it('fails with the messages that were sent', function (): void {
    useFakeableChannel();
    Logward::fake();

    Logward::assertNothingLogged();
    Log::channel('secure')->warning('payment retried');

    expect(fn () => Logward::assertNothingLogged())->toThrow(ExpectationFailedException::class, '[warning] payment retried')
        ->and(fn () => Logward::assertLogged('payment failed'))->toThrow(ExpectationFailedException::class, 'No matching record')
        ->and(fn () => Logward::assertNeverSent('payment retried'))->toThrow(ExpectationFailedException::class, 'was sent in 2 line(s)');
});

it('finds text that JSON escapes', function (): void {
    useFakeableChannel();
    Logward::fake();

    Log::channel('secure')->info('quoted "token-abc" here');

    expect(fn () => Logward::assertNeverSent('"token-abc"'))->toThrow(ExpectationFailedException::class);
});

it('rebuilds channels that were created before the fake', function (): void {
    $paths = useFakeableChannel();

    Log::channel('secure')->info('before the fake');
    Logward::fake();
    Log::channel('secure')->info('after the fake');

    Logward::assertLoggedTimes('after the fake', 1, 'local');
    Logward::assertNotLogged('before the fake');

    expect(file_get_contents($paths['local']))->toContain('before the fake')
        ->not->toContain('after the fake');
});

it('explains that fake() comes first', function (): void {
    expect(fn () => Logward::assertNothingLogged())->toThrow(LogicException::class, 'Call Logward::fake()');
});
