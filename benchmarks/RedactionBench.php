<?php

declare(strict_types=1);

namespace Logward\Benchmarks;

use Logward\Benchmarks\Support\Fixtures;
use Logward\Redaction\Redactor;
use PhpBench\Attributes as Bench;

/**
 * Cost of PII redaction for one record's message and context.
 */
#[Bench\Revs(2000)]
#[Bench\Iterations(5)]
#[Bench\Warmup(1)]
#[Bench\BeforeMethods('setUp')]
final class RedactionBench
{
    private Redactor $redactor;

    /** @var array<string, mixed> */
    private array $context;

    public function setUp(): void
    {
        $this->redactor = new Redactor(Fixtures::redaction());
        $this->context = Fixtures::context();
    }

    /** A typical context array with a nested user and a secret key. */
    public function benchContext(): void
    {
        $this->redactor->redactArray($this->context);
    }

    /** A message with no personal data: the common case, mostly prefilter hits. */
    public function benchCleanMessage(): void
    {
        $this->redactor->redactString('Order 42 created in 12 ms for plan pro');
    }

    /** A message with an email and a card number to replace. */
    public function benchDirtyMessage(): void
    {
        $this->redactor->redactString('Payment by jane@example.com with card 4111 1111 1111 1111 failed');
    }
}
