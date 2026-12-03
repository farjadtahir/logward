<?php

declare(strict_types=1);

namespace Logward\Benchmarks;

use Logward\Benchmarks\Support\Fixtures;
use Logward\Benchmarks\Support\NullDestination;
use Logward\Config\BufferSettings;
use Logward\Config\DetailProfile;
use Logward\Formatters\JsonLinesFormatter;
use Logward\Handlers\DestinationBuffer;
use Logward\Handlers\LogwardHandler;
use Logward\Processors\ContextProcessor;
use Logward\Processors\DetailProfileProcessor;
use Logward\Processors\ProcessorPipeline;
use Logward\Processors\RedactionProcessor;
use Logward\Redaction\Redactor;
use Logward\Support\FallbackWriter;
use Monolog\Level;
use Monolog\Logger;
use PhpBench\Attributes as Bench;

/**
 * Full cost of one Log::info() call through a Logward channel, without I/O:
 * level check, processors, formatting and buffering.
 */
#[Bench\Revs(2000)]
#[Bench\Iterations(5)]
#[Bench\Warmup(1)]
#[Bench\BeforeMethods('setUp')]
final class PipelineBench
{
    private Logger $withPii;

    private Logger $withoutPii;

    /** @var array<string, mixed> */
    private array $context;

    public function setUp(): void
    {
        $this->withPii = $this->logger(true);
        $this->withoutPii = $this->logger(false);
        $this->context = Fixtures::context();
    }

    /** The default setup: profile, static fields and PII redaction. */
    public function benchRecordWithPii(): void
    {
        $this->withPii->info('Order 42 created for jane@example.com', $this->context);
    }

    /** PII switched off: redaction is not in the pipeline at all. */
    public function benchRecordWithoutPii(): void
    {
        $this->withoutPii->info('Order 42 created for jane@example.com', $this->context);
    }

    /** A debug call on an info channel: should cost almost nothing. */
    public function benchBelowLevel(): void
    {
        $this->withPii->debug('Cache lookup', $this->context);
    }

    private function logger(bool $pii): Logger
    {
        $fallback = new FallbackWriter(null, static fn () => null);
        $buffer = new DestinationBuffer(new NullDestination, new BufferSettings(100, 262_144, 0), $fallback);
        $handler = new LogwardHandler([$buffer], $fallback, Level::Info);
        $handler->setFormatter(new JsonLinesFormatter);

        $processors = [
            new ContextProcessor(['app' => 'shop', 'env' => 'production', 'host' => 'web-1']),
            new DetailProfileProcessor(new DetailProfile('standard', true, true, true, 15, 8192)),
        ];

        if ($pii) {
            $processors[] = new RedactionProcessor(new Redactor(Fixtures::redaction()));
        }

        $handler->pushProcessor(new ProcessorPipeline($processors));

        return new Logger('production', [$handler]);
    }
}
