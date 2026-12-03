<?php

declare(strict_types=1);

use Logward\Config\DetailProfile;
use Logward\Processors\DetailProfileProcessor;
use Monolog\Level;
use Monolog\LogRecord;

function profileRecord(string $message, array $context = [], array $extra = []): LogRecord
{
    return new LogRecord(new DateTimeImmutable, 'test', Level::Error, $message, $context, $extra);
}

it('drops context and extra but keeps an exception summary in a lean profile', function (): void {
    $processor = new DetailProfileProcessor(new DetailProfile('minimal', false, false, false, 0, 0));

    $record = $processor(profileRecord('failed', ['exception' => new RuntimeException('boom'), 'user' => 1], ['app' => 'x']));

    expect($record->extra)->toBe([])
        ->and(array_keys($record->context))->toBe(['exception'])
        ->and($record->context['exception']['message'])->toBe('boom')
        ->and($record->context['exception'])->not->toHaveKey('trace');
});

it('keeps a bounded trace without frame arguments when traces are on', function (): void {
    $processor = new DetailProfileProcessor(new DetailProfile('full', true, true, true, 1, 0));

    $record = $processor(profileRecord('failed', ['exception' => new RuntimeException('boom', 0, new LogicException('root'))]));
    $exception = $record->context['exception'];

    expect($exception['trace'])->toHaveCount(2)
        ->and($exception['trace'][1])->toStartWith('... ')
        ->and($exception['previous']['message'])->toBe('root');
});

it('truncates long messages on a byte budget without breaking UTF-8', function (): void {
    $processor = new DetailProfileProcessor(new DetailProfile('minimal', true, true, false, 0, 5));

    $record = $processor(profileRecord('ééééé'));

    expect($record->message)->toBe('éé [truncated]')
        ->and(mb_check_encoding($record->message, 'UTF-8'))->toBeTrue();
});
