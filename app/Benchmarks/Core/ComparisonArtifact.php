<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use App\Benchmarks\Stats\MetricComparison;
use App\Benchmarks\Stats\Verdict;
use InvalidArgumentException;

readonly class ComparisonArtifact
{
    /**
     * @param  list<string>  $interleavedOrder
     * @param  array<string, mixed>  $environment
     * @param  list<array<string, mixed>>  $baseRuns
     * @param  list<array<string, mixed>>  $candidateRuns
     * @param  list<MetricComparison>  $metrics
     * @param  list<string>  $inconclusiveReasons
     */
    public function __construct(
        public Suite $suite,
        public Driver $driver,
        public string $baseRef,
        public string $candidateRef,
        public array $interleavedOrder,
        public int $runsPerSide,
        public array $environment,
        public RunConfig $config,
        public array $baseRuns,
        public array $candidateRuns,
        public array $metrics,
        public Verdict $verdict,
        public array $inconclusiveReasons = [],
        public ?string $limiterSummary = null,
        public string $scopeStatement = '',
    ) {
        if ($runsPerSide < 1) {
            throw new InvalidArgumentException('ComparisonArtifact requires runsPerSide >= 1.');
        }
    }
}
