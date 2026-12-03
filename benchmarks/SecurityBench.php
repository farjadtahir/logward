<?php

declare(strict_types=1);

namespace Logward\Benchmarks;

use Logward\Benchmarks\Support\Fixtures;
use Logward\Security\HashChain;
use Logward\Security\LineEncrypter;
use PhpBench\Attributes as Bench;

/**
 * Cost per line of encryption and the hash chain.
 */
#[Bench\Revs(2000)]
#[Bench\Iterations(5)]
#[Bench\Warmup(1)]
#[Bench\BeforeMethods('setUp')]
final class SecurityBench
{
    private LineEncrypter $encrypter;

    private HashChain $chain;

    private string $line;

    public function setUp(): void
    {
        $this->encrypter = new LineEncrypter(Fixtures::keyRing('k1', 'a'));
        $this->chain = new HashChain(Fixtures::keyRing('i1', 'b'));
        $this->line = Fixtures::line();
    }

    public function benchEncrypt(): void
    {
        $this->encrypter->transform($this->line);
    }

    public function benchHashChain(): void
    {
        $this->chain->transform($this->line);
    }

    public function benchEncryptAndChain(): void
    {
        $this->chain->transform($this->encrypter->transform($this->line));
    }
}
