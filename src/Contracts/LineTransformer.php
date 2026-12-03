<?php

declare(strict_types=1);

namespace Logward\Contracts;

use Logward\Exceptions\LogwardException;

/**
 * Changes one formatted line before it is buffered for a destination.
 *
 * Transformers run before buffering, not inside the destination, so a batch
 * that fails and goes to the fallback file is already transformed. That is
 * what keeps an encrypted destination's fallback file encrypted too.
 */
interface LineTransformer
{
    /**
     * @param  string  $line  One JSON object followed by "\n".
     * @return string The transformed line, also one JSON object followed by "\n".
     *
     * @throws LogwardException When the line cannot be transformed. The record is then dropped, never written untransformed.
     */
    public function transform(string $line): string;
}
