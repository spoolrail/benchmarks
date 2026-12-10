<?php

declare(strict_types=1);

namespace App\Benchmarks\Stats;

readonly class MetricComparison
{
    /**
     * @param  list<string>  $inconclusiveReasons
     */
    public function __construct(
        public string $metric,
        public string $unit,
        public bool $higherIsBetter,
        public string $metricType,
        public SampleStats $base,
        public SampleStats $candidate,
        public float $absoluteDelta,
        public float $percentDelta,
        public bool $rangesOverlap,
        public float $pValue,
        public Verdict $verdict,
        public array $inconclusiveReasons = [],
    ) {}
}
