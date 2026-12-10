<?php

declare(strict_types=1);

namespace App\Benchmarks\Stats;

use InvalidArgumentException;

readonly class SampleStats
{
    public function __construct(
        public int $count,
        public float $min,
        public float $median,
        public float $max,
        public float $mean,
        public float $p95,
        public float $p99,
        public float $spreadPercent,
    ) {
        if ($count < 1) {
            throw new InvalidArgumentException('SampleStats requires at least one sample.');
        }
    }

    /**
     * @param  list<float|int>  $values
     */
    public static function fromValues(array $values): self
    {
        if ($values === []) {
            throw new InvalidArgumentException('Cannot compute SampleStats from an empty sample.');
        }

        $sorted = array_map(static fn (float|int $value): float => (float) $value, $values);
        sort($sorted, SORT_NUMERIC);

        $count = count($sorted);
        $min = $sorted[0];
        $max = $sorted[$count - 1];
        $mean = array_sum($sorted) / $count;
        $median = self::percentile($sorted, 0.50);
        $p95 = self::percentile($sorted, 0.95);
        $p99 = self::percentile($sorted, 0.99);
        $spreadPercent = abs($median) > 0.0
            ? (($max - $min) / abs($median)) * 100.0
            : 0.0;

        return new self(
            count: $count,
            min: $min,
            median: $median,
            max: $max,
            mean: $mean,
            p95: $p95,
            p99: $p99,
            spreadPercent: $spreadPercent,
        );
    }

    public function range(): float
    {
        return $this->max - $this->min;
    }

    /**
     * @return array{
     *     count: int,
     *     min: float,
     *     median: float,
     *     max: float,
     *     mean: float,
     *     p95: float,
     *     p99: float,
     *     spread_percent: float
     * }
     */
    public function toArray(): array
    {
        return [
            'count' => $this->count,
            'min' => $this->min,
            'median' => $this->median,
            'max' => $this->max,
            'mean' => $this->mean,
            'p95' => $this->p95,
            'p99' => $this->p99,
            'spread_percent' => $this->spreadPercent,
        ];
    }

    /**
     * Linear-interpolation (R-7) percentile over a pre-sorted non-empty list.
     *
     * @param  non-empty-list<float>  $sorted
     */
    private static function percentile(array $sorted, float $fraction): float
    {
        $count = count($sorted);

        if ($count === 1) {
            return $sorted[0];
        }

        $position = $fraction * ($count - 1);
        $lowerIndex = (int) floor($position);
        $upperIndex = (int) ceil($position);

        if ($lowerIndex === $upperIndex) {
            return $sorted[$lowerIndex];
        }

        $weight = $position - $lowerIndex;

        return $sorted[$lowerIndex] + ($sorted[$upperIndex] - $sorted[$lowerIndex]) * $weight;
    }
}
