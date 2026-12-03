<?php

declare(strict_types=1);

namespace Logward\Transport;

/**
 * Splits a batch into request sized chunks without encoding anything.
 *
 * Sizes are worked out from line lengths alone, so a batch is measured in
 * one cheap pass and every line is encoded only once, when its chunk is
 * sent.
 */
final class PayloadChunker
{
    /**
     * @param  list<string>  $lines  Lines ending in "\n"; the newline is not counted.
     * @param  int  $maxBytes  Largest request body allowed, before compression.
     * @param  int  $maxRecords  Most lines allowed in one request.
     * @param  int  $perLineOverhead  Bytes added per line by the encoding (separators, injected fields).
     * @param  int  $fixedOverhead  Bytes added once per request (array brackets).
     * @return array{chunks: list<list<string>>, oversized: list<string>} Lines that can never fit go to oversized.
     */
    public static function split(array $lines, int $maxBytes, int $maxRecords, int $perLineOverhead = 1, int $fixedOverhead = 2): array
    {
        $chunks = [];
        $oversized = [];
        $current = [];
        $currentBytes = $fixedOverhead;

        foreach ($lines as $line) {
            $size = strlen($line) - 1 + $perLineOverhead;

            if ($fixedOverhead + $size > $maxBytes) {
                $oversized[] = $line;

                continue;
            }

            if ($current !== [] && (count($current) >= $maxRecords || $currentBytes + $size > $maxBytes)) {
                $chunks[] = $current;
                $current = [];
                $currentBytes = $fixedOverhead;
            }

            $current[] = $line;
            $currentBytes += $size;
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return ['chunks' => $chunks, 'oversized' => $oversized];
    }
}
