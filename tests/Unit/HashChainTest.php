<?php

declare(strict_types=1);

use Logward\Exceptions\LogwardException;
use Logward\Security\ChainVerifier;
use Logward\Security\HashChain;

/**
 * @return list<string>
 */
function chainedLines(int $count, ?HashChain $chain = null): array
{
    $chain ??= new HashChain(testKeyRing('i1', 'z'));
    $lines = [];

    for ($i = 0; $i < $count; $i++) {
        $lines[] = $chain->transform(json_encode(['n' => $i, 'note' => 'has "_chain":{ inside'])."\n");
    }

    return $lines;
}

/**
 * @param  list<string>  $lines
 */
function verifyLines(array $lines): Logward\Security\VerificationReport
{
    $verifier = new ChainVerifier(testKeyRing('i1', 'z'));

    foreach ($lines as $index => $line) {
        $verifier->check($line, 'app.log:'.($index + 1));
    }

    return $verifier->report();
}

it('appends chain fields and keeps the line valid JSON', function (): void {
    $line = chainedLines(1)[0];
    $decoded = json_decode($line, true);

    expect($decoded['n'])->toBe(0)
        ->and($decoded['_chain']['seq'])->toBe(0)
        ->and($decoded['_chain']['prev'])->toBe(HashChain::GENESIS)
        ->and(substr_count($line, "\n"))->toBe(1);
});

it('splits a chained line back into the original record', function (): void {
    $original = json_encode(['n' => 0, 'note' => 'has "_chain":{ inside']);
    $chain = new HashChain(testKeyRing('i1', 'z'));

    expect(HashChain::split($chain->transform($original."\n"))['record'])->toBe($original)
        ->and(HashChain::split($chain->transform("{}\n"))['record'])->toBe('{}')
        ->and(HashChain::split($original)['chain'])->toBeNull();
});

it('rejects lines that are not JSON objects', function (): void {
    expect(fn () => (new HashChain(testKeyRing()))->transform("plain text\n"))->toThrow(LogwardException::class);
});

it('verifies an untouched chain', function (): void {
    $report = verifyLines(chainedLines(5));

    expect($report->passed())->toBeTrue()
        ->and($report->records)->toBe(5)
        ->and($report->streams)->toBe(1);
});

it('verifies interleaved streams from several workers', function (): void {
    $a = chainedLines(3);
    $b = chainedLines(3);

    expect(verifyLines([$a[0], $b[0], $a[1], $b[1], $b[2], $a[2]])->passed())->toBeTrue();
});

it('detects tampering', function (callable $tamper, string $message): void {
    $report = verifyLines($tamper(chainedLines(5)));

    expect($report->passed())->toBeFalse()
        ->and(implode("\n", $report->problems))->toContain($message);
})->with([
    'edited line' => [function (array $lines): array {
        $lines[2] = str_replace('"n":2', '"n":9', $lines[2]);

        return $lines;
    }, 'app.log:3: line was altered'],
    'deleted line' => [function (array $lines): array {
        unset($lines[2]);

        return array_values($lines);
    }, 'jumps from line 1 to 3 (lines missing)'],
    'swapped lines' => [function (array $lines): array {
        [$lines[1], $lines[2]] = [$lines[2], $lines[1]];

        return $lines;
    }, 'lines missing'],
    'unknown key' => [function (array $lines): array {
        $lines[1] = str_replace('"kid":"i1"', '"kid":"i9"', $lines[1]);

        return $lines;
    }, 'unknown key "i9"'],
]);

it('fails on inserted unchained lines unless allowed', function (): void {
    $lines = chainedLines(2);
    array_splice($lines, 1, 0, ['{"message":"forged"}']);

    $report = verifyLines($lines);

    expect($report->unchained)->toBe(1)
        ->and($report->passed())->toBeFalse()
        ->and($report->passed(allowUnchained: true))->toBeTrue();
});

it('notes streams that continue from an older file', function (): void {
    $report = verifyLines(array_slice(chainedLines(4), 2));

    expect($report->passed())->toBeTrue()
        ->and($report->notes[0])->toContain('starts at line 2');
});

it('verifies lines signed with a rotated out key', function (): void {
    $old = chainedLines(2, new HashChain(testKeyRing('i0', 'y')));
    $verifier = new ChainVerifier(testKeyRing('i1', 'z', ['i0' => testKey('y')]));

    foreach ($old as $index => $line) {
        $verifier->check($line, (string) $index);
    }

    expect($verifier->report()->passed())->toBeTrue();
});
