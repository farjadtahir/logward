<?php

declare(strict_types=1);

namespace Logward\Security;

/**
 * Outcome of checking one or more log files with ChainVerifier.
 */
final class VerificationReport
{
    /**
     * @param  int  $records  Lines checked.
     * @param  int  $streams  Distinct writer streams seen.
     * @param  int  $unchained  Lines without chain fields.
     * @param  list<string>  $problems  Evidence of tampering or loss, one message each.
     * @param  list<string>  $notes  Things worth knowing that are not failures.
     */
    public function __construct(
        public readonly int $records,
        public readonly int $streams,
        public readonly int $unchained,
        public readonly array $problems,
        public readonly array $notes,
    ) {}

    public function passed(bool $allowUnchained = false): bool
    {
        return $this->problems === [] && ($allowUnchained || $this->unchained === 0);
    }
}
