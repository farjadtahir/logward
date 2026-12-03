<?php

declare(strict_types=1);

namespace Logward\Security;

use Logward\Contracts\LineTransformer;

/**
 * Compiled security options for one destination.
 *
 * Holds only immutable key rings. The transformers, which carry per
 * process state such as the chain position, are created fresh by
 * transformers() when the channel is built.
 */
final class DestinationSecurity
{
    public function __construct(
        public readonly ?KeyRing $encryption = null,
        public readonly ?KeyRing $integrity = null,
    ) {}

    /**
     * Encryption runs first and the chain is added on top, so the chain can
     * be verified without the encryption key.
     *
     * @return list<LineTransformer>
     */
    public function transformers(): array
    {
        $transformers = [];

        if ($this->encryption !== null) {
            $transformers[] = new LineEncrypter($this->encryption);
        }

        if ($this->integrity !== null) {
            $transformers[] = new HashChain($this->integrity);
        }

        return $transformers;
    }
}
