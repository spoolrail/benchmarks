<?php

declare(strict_types=1);

namespace App\Benchmarks\Stats;

final class VerdictClassifier
{
    public const int MIN_RUNS_PER_SIDE = 5;

    public const float DEFAULT_ALPHA = 0.05;

    /**
     * @var list<string>
     */
    private const array WALL_CLOCK_METRIC_TYPES = [
        'wall_clock',
        'throughput',
        'latency',
    ];

    /**
     * @var list<string>
     */
    private const array SIZE_METRIC_TYPES = [
        'memory',
        'size',
    ];

    /**
     * Classify a base-vs-candidate metric comparison according to benchmark discipline.
     *
     * @param  list<float|int>  $baseValues
     * @param  list<float|int>  $candidateValues
     * @param  list<string>  $verificationFailureReasons
     * @param  list<string>  $extraInconclusiveReasons
     */
    public function classify(
        string $metric,
        string $unit,
        bool $higherIsBetter,
        array $baseValues,
        array $candidateValues,
        string $metricType = 'wall_clock',
        ?bool $useSizeVerdicts = null,
        bool $verificationPassed = true,
        array $verificationFailureReasons = [],
        bool $hostContentionDetected = false,
        bool $emulatorBound = false,
        bool $interleaved = true,
        bool $tuned = true,
        bool $limiterIdentified = true,
        int $minRunsPerSide = self::MIN_RUNS_PER_SIDE,
        float $alpha = self::DEFAULT_ALPHA,
        array $extraInconclusiveReasons = [],
    ): MetricComparison {
        $baseStats = SampleStats::fromValues($baseValues);
        $candidateStats = SampleStats::fromValues($candidateValues);

        $absoluteDelta = $candidateStats->median - $baseStats->median;
        $percentDelta = abs($baseStats->median) > 0.0
            ? ($absoluteDelta / abs($baseStats->median)) * 100.0
            : 0.0;

        $rangesOverlap = $baseStats->min <= $candidateStats->max
            && $candidateStats->min <= $baseStats->max;

        $pValue = MannWhitneyU::pValue($baseValues, $candidateValues);

        $inconclusiveReasons = [];

        if ($baseStats->count < $minRunsPerSide || $candidateStats->count < $minRunsPerSide) {
            $inconclusiveReasons[] = sprintf(
                'fewer than %d runs per side (%d base, %d candidate)',
                $minRunsPerSide,
                $baseStats->count,
                $candidateStats->count,
            );
        }

        if (! $verificationPassed) {
            if ($verificationFailureReasons !== []) {
                foreach ($verificationFailureReasons as $reason) {
                    $inconclusiveReasons[] = 'verification gate failed: '.$reason;
                }
            } else {
                $inconclusiveReasons[] = 'verification gate failed';
            }
        }

        if ($hostContentionDetected) {
            $inconclusiveReasons[] = 'host contention detected during measurement';
        }

        if ($emulatorBound && self::isWallClockMetricType($metricType)) {
            $inconclusiveReasons[] = 'emulator-bound (wall-clock inconclusive)';
        }

        if (! $tuned) {
            $inconclusiveReasons[] = 'side ran untuned';
        }

        if (! $interleaved && $rangesOverlap) {
            $inconclusiveReasons[] = 'non-interleaved comparison with overlapping ranges';
        }

        foreach ($extraInconclusiveReasons as $reason) {
            if ($reason !== '') {
                $inconclusiveReasons[] = $reason;
            }
        }

        $inconclusiveReasons = array_values(array_unique($inconclusiveReasons));

        if ($inconclusiveReasons !== []) {
            return new MetricComparison(
                metric: $metric,
                unit: $unit,
                higherIsBetter: $higherIsBetter,
                metricType: $metricType,
                base: $baseStats,
                candidate: $candidateStats,
                absoluteDelta: $absoluteDelta,
                percentDelta: $percentDelta,
                rangesOverlap: $rangesOverlap,
                pValue: $pValue,
                verdict: Verdict::Inconclusive,
                inconclusiveReasons: $inconclusiveReasons,
            );
        }

        $maxRunVariation = max($baseStats->range(), $candidateStats->range());

        if ($absoluteDelta === 0.0
            || $pValue > $alpha
            || ($rangesOverlap && abs($absoluteDelta) <= $maxRunVariation)
        ) {
            return new MetricComparison(
                metric: $metric,
                unit: $unit,
                higherIsBetter: $higherIsBetter,
                metricType: $metricType,
                base: $baseStats,
                candidate: $candidateStats,
                absoluteDelta: $absoluteDelta,
                percentDelta: $percentDelta,
                rangesOverlap: $rangesOverlap,
                pValue: $pValue,
                verdict: Verdict::NoMeasurableDifference,
            );
        }

        if (! $limiterIdentified) {
            return new MetricComparison(
                metric: $metric,
                unit: $unit,
                higherIsBetter: $higherIsBetter,
                metricType: $metricType,
                base: $baseStats,
                candidate: $candidateStats,
                absoluteDelta: $absoluteDelta,
                percentDelta: $percentDelta,
                rangesOverlap: $rangesOverlap,
                pValue: $pValue,
                verdict: Verdict::Inconclusive,
                inconclusiveReasons: ['claimed difference without identified limiter or breakdown'],
            );
        }

        $isSizeMetric = $useSizeVerdicts ?? in_array($metricType, self::SIZE_METRIC_TYPES, true);
        $improved = $higherIsBetter ? $absoluteDelta > 0.0 : $absoluteDelta < 0.0;

        $verdict = $isSizeMetric
            ? ($improved ? Verdict::Smaller : Verdict::Larger)
            : ($improved ? Verdict::Faster : Verdict::Slower);

        return new MetricComparison(
            metric: $metric,
            unit: $unit,
            higherIsBetter: $higherIsBetter,
            metricType: $metricType,
            base: $baseStats,
            candidate: $candidateStats,
            absoluteDelta: $absoluteDelta,
            percentDelta: $percentDelta,
            rangesOverlap: $rangesOverlap,
            pValue: $pValue,
            verdict: $verdict,
        );
    }

    /**
     * Derive an overall verdict and aggregated inconclusive reasons from a list of metric comparisons.
     *
     * @param  list<MetricComparison>  $comparisons
     * @param  list<string>  $additionalInconclusiveReasons
     * @return array{verdict: Verdict, reasons: list<string>}
     */
    public function classifyOverall(array $comparisons, array $additionalInconclusiveReasons = []): array
    {
        $reasons = array_values(array_filter(
            $additionalInconclusiveReasons,
            static fn (string $reason): bool => $reason !== '',
        ));

        foreach ($comparisons as $comparison) {
            if ($comparison->verdict === Verdict::Inconclusive) {
                foreach ($comparison->inconclusiveReasons as $reason) {
                    $reasons[] = $reason;
                }
            }
        }

        $reasons = array_values(array_unique($reasons));

        if ($comparisons === []) {
            return [
                'verdict' => Verdict::Inconclusive,
                'reasons' => $reasons !== [] ? $reasons : ['no metrics available for comparison'],
            ];
        }

        if ($reasons !== []) {
            return [
                'verdict' => Verdict::Inconclusive,
                'reasons' => $reasons,
            ];
        }

        // Primary metric is the first metric in the list.
        return [
            'verdict' => $comparisons[0]->verdict,
            'reasons' => [],
        ];
    }

    public static function isWallClockMetricType(string $metricType): bool
    {
        return in_array($metricType, self::WALL_CLOCK_METRIC_TYPES, true);
    }
}
