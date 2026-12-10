<?php

declare(strict_types=1);

namespace App\Benchmarks\Stats;

use InvalidArgumentException;

final class MannWhitneyU
{
    public const int EXACT_COMBINED_LIMIT = 20;

    /**
     * Compute the two-sided Mann-Whitney U test p-value.
     *
     * Uses exact combinatorial rank-sum distribution (with exact midrank tie handling)
     * when n1 + n2 <= 20, and continuity-corrected normal approximation for larger samples.
     *
     * @param  list<float|int>  $sampleA
     * @param  list<float|int>  $sampleB
     */
    public static function pValue(array $sampleA, array $sampleB): float
    {
        return self::test($sampleA, $sampleB)['p_value'];
    }

    /**
     * @param  list<float|int>  $sampleA
     * @param  list<float|int>  $sampleB
     * @return array{u: float, p_value: float, exact: bool}
     */
    public static function test(array $sampleA, array $sampleB): array
    {
        $n1 = count($sampleA);
        $n2 = count($sampleB);

        if ($n1 === 0 || $n2 === 0) {
            throw new InvalidArgumentException('Mann-Whitney U test requires non-empty samples on both sides.');
        }

        $combined = [];

        foreach ($sampleA as $value) {
            $combined[] = ['value' => (float) $value, 'group' => 0];
        }

        foreach ($sampleB as $value) {
            $combined[] = ['value' => (float) $value, 'group' => 1];
        }

        usort(
            $combined,
            static fn (array $left, array $right): int => $left['value'] <=> $right['value'],
        );

        $total = $n1 + $n2;
        $doubledRanks = [];
        $tieSizes = [];
        $doubledRankSumA = 0;

        $index = 0;
        while ($index < $total) {
            $end = $index;
            $currentValue = $combined[$index]['value'];

            while ($end + 1 < $total && $combined[$end + 1]['value'] === $currentValue) {
                $end++;
            }

            $tieSize = $end - $index + 1;
            $tieSizes[] = $tieSize;

            // Midrank for 1-based positions ($index + 1)..($end + 1) is ($index + $end + 2) / 2.
            // Storing doubled midranks keeps all arithmetic strictly integer.
            $doubledMidrank = $index + $end + 2;

            for ($cursor = $index; $cursor <= $end; $cursor++) {
                $doubledRanks[] = $doubledMidrank;

                if ($combined[$cursor]['group'] === 0) {
                    $doubledRankSumA += $doubledMidrank;
                }
            }

            $index = $end + 1;
        }

        $rankSumA = $doubledRankSumA / 2.0;
        $u1 = $rankSumA - ($n1 * ($n1 + 1)) / 2.0;
        $u2 = ($n1 * $n2) - $u1;
        $u = min($u1, $u2);

        if ($total <= self::EXACT_COMBINED_LIMIT) {
            $pValue = self::exactTwoSidedPValue($doubledRanks, $n1, $doubledRankSumA);

            return [
                'u' => $u,
                'p_value' => $pValue,
                'exact' => true,
            ];
        }

        $pValue = self::normalApproximationPValue($u, $n1, $n2, $tieSizes);

        return [
            'u' => $u,
            'p_value' => $pValue,
            'exact' => false,
        ];
    }

    /**
     * Exact two-sided permutation p-value over all C(N, n1) subsets of the doubled midranks.
     *
     * @param  list<int>  $doubledRanks
     */
    private static function exactTwoSidedPValue(array $doubledRanks, int $n1, int $observedDoubledSum): float
    {
        $total = count($doubledRanks);
        $targetSize = min($n1, $total - $n1);

        // If we track the complementary group size, adjust the observed sum symmetrically.
        $allDoubledSum = array_sum($doubledRanks);
        $trackedObservedSum = $targetSize === $n1
            ? $observedDoubledSum
            : $allDoubledSum - $observedDoubledSum;

        // dp[k][sum] = number of subsets of size k having exact doubled-rank sum.
        /** @var array<int, array<int, int>> $dp */
        $dp = [0 => [0 => 1]];

        foreach ($doubledRanks as $rank) {
            $maxK = min($targetSize, count($dp));

            for ($k = $maxK - 1; $k >= 0; $k--) {
                $nextK = $k + 1;

                if (! isset($dp[$nextK])) {
                    $dp[$nextK] = [];
                }

                foreach ($dp[$k] as $sum => $ways) {
                    $nextSum = $sum + $rank;
                    $dp[$nextK][$nextSum] = ($dp[$nextK][$nextSum] ?? 0) + $ways;
                }
            }
        }

        $distribution = $dp[$targetSize] ?? [];
        $totalCombinations = array_sum($distribution);

        if ($totalCombinations === 0) {
            return 1.0;
        }

        // Mean of doubled rank sum for subset of size targetSize is targetSize * (total + 1).
        $meanDoubledSum = $targetSize * ($total + 1);
        $observedDeviation = abs($trackedObservedSum - $meanDoubledSum);
        $extremeCombinations = 0;

        foreach ($distribution as $sum => $ways) {
            if (abs($sum - $meanDoubledSum) >= $observedDeviation) {
                $extremeCombinations += $ways;
            }
        }

        return min(1.0, $extremeCombinations / $totalCombinations);
    }

    /**
     * Continuity-corrected normal approximation with exact tie variance adjustment.
     *
     * @param  list<int>  $tieSizes
     */
    private static function normalApproximationPValue(float $u, int $n1, int $n2, array $tieSizes): float
    {
        $total = $n1 + $n2;
        $meanU = ($n1 * $n2) / 2.0;

        $tieTerm = 0.0;
        foreach ($tieSizes as $tieSize) {
            if ($tieSize > 1) {
                $tieTerm += ($tieSize ** 3) - $tieSize;
            }
        }

        $varianceU = (($n1 * $n2) / 12.0) * (($total + 1) - ($tieTerm / ($total * ($total - 1))));

        if ($varianceU <= 0.0) {
            return 1.0;
        }

        $stdDev = sqrt($varianceU);
        $numerator = max(0.0, abs($u - $meanU) - 0.5);
        $z = $numerator / $stdDev;

        return min(1.0, self::erfc($z / M_SQRT2));
    }

    /**
     * Complementary error function erfc(x) for x >= 0 (Abramowitz & Stegun 7.1.26, error < 1.5e-7).
     */
    private static function erfc(float $x): float
    {
        $z = abs($x);
        $t = 1.0 / (1.0 + 0.3275911 * $z);

        $poly = ((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592;
        $erfc = $poly * $t * exp(-$z * $z);

        return $x >= 0.0 ? $erfc : 2.0 - $erfc;
    }
}
