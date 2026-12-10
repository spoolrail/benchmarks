<?php

declare(strict_types=1);

namespace App\Benchmarks\Suites;

use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use Closure;

interface BenchmarkSuite
{
    public function suite(): Suite;

    /**
     * Execute the benchmark suite and return the canonical RunArtifact.
     *
     * @param  Closure(string): void|null  $progress
     * @param  array<string, mixed>  $options
     */
    public function run(RunConfig $config, ?Closure $progress = null, array $options = []): RunArtifact;
}
