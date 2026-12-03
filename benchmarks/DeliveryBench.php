<?php

declare(strict_types=1);

namespace Logward\Benchmarks;

use Logward\Benchmarks\Support\Fixtures;
use Logward\Benchmarks\Support\NullHttpClient;
use Logward\Contracts\HttpClient;
use Logward\Delivery\SpoolDestination;
use Logward\Destinations\DatadogDestination;
use Logward\State\MemoryStore;
use Logward\Transport\HostPolicy;
use Logward\Transport\HttpDependencies;
use PhpBench\Attributes as Bench;

/**
 * Cost of handing a batch of 100 lines to a destination, without the network:
 * Datadog encoding and gzip, and writing a spool file.
 */
#[Bench\Revs(200)]
#[Bench\Iterations(5)]
#[Bench\Warmup(1)]
#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
final class DeliveryBench
{
    private DatadogDestination $datadog;

    private SpoolDestination $spool;

    private string $spoolDirectory;

    /** @var list<string> */
    private array $batch;

    public function setUp(): void
    {
        $dependencies = new HttpDependencies(new MemoryStore, new HostPolicy, static fn (): HttpClient => new NullHttpClient);
        $this->datadog = DatadogDestination::fromConfig('datadog', ['api_key' => 'benchmark', 'hostname' => 'web-1'], $dependencies);

        $this->spoolDirectory = sys_get_temp_dir().'/logward-bench-'.bin2hex(random_bytes(4));
        $this->spool = new SpoolDestination('spool', $this->spoolDirectory, 0);

        $this->batch = array_map(Fixtures::line(...), range(1, 100));
    }

    public function tearDown(): void
    {
        foreach (glob($this->spoolDirectory.'/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->spoolDirectory)) {
            rmdir($this->spoolDirectory);
        }
    }

    /** Build the JSON array, inject reserved fields and gzip it. */
    public function benchDatadogBatch(): void
    {
        $this->datadog->send($this->batch);
    }

    /** Write one atomic spool file. */
    public function benchSpoolBatch(): void
    {
        $this->spool->send($this->batch);
    }
}
