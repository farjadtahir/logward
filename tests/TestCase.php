<?php

declare(strict_types=1);

namespace Logward\Tests;

use Logward\LogwardServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [LogwardServiceProvider::class];
    }
}
