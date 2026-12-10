<?php

declare(strict_types=1);

use App\Benchmarks\Stats\MannWhitneyU;

test('computes exact two-sided p-value 0.0079 for completely separated 5v5 samples', function (): void {
    // --- Arrange ---
    $base = [1_000.0, 1_010.0, 1_020.0, 1_030.0, 1_040.0];
    $candidate = [1_400.0, 1_410.0, 1_420.0, 1_430.0, 1_440.0];

    // --- Act ---
    $result = MannWhitneyU::test($base, $candidate);

    // --- Assert ---
    expect($result['exact'])->toBeTrue();
    expect($result['u'])->toBe(0.0);
    expect(round($result['p_value'], 4))->toBe(0.0079);
});

test('handles overlapping 5v5 ranges with exact combinatorial p-values', function (): void {
    // --- Arrange ---
    $base = [100.0, 102.0, 104.0, 106.0, 112.0];
    $candidate = [105.0, 108.0, 110.0, 114.0, 116.0];

    // --- Act ---
    $result = MannWhitneyU::test($base, $candidate);

    // --- Assert ---
    // U = 4 on 5v5 gives exact two-sided p = 24 / 252 = 0.095238...
    expect($result['exact'])->toBeTrue();
    expect($result['u'])->toBe(4.0);
    expect(round($result['p_value'], 4))->toBe(0.0952);
});

test('handles ties accurately with exact midrank permutations', function (): void {
    // --- Arrange ---
    $identicalA = [50.0, 50.0, 50.0, 50.0, 50.0];
    $identicalB = [50.0, 50.0, 50.0, 50.0, 50.0];

    $partialTieA = [10.0, 10.0, 12.0, 14.0, 16.0];
    $partialTieB = [16.0, 18.0, 20.0, 22.0, 24.0];

    // --- Act ---
    $identical = MannWhitneyU::test($identicalA, $identicalB);
    $partialTie = MannWhitneyU::test($partialTieA, $partialTieB);

    // --- Assert ---
    expect($identical['exact'])->toBeTrue();
    expect($identical['p_value'])->toBe(1.0);
    expect($partialTie['exact'])->toBeTrue();
    expect($partialTie['u'])->toBe(0.5);
    expect($partialTie['p_value'])->toBeLessThan(0.02);
});

test('uses continuity-corrected normal approximation when combined sample exceeds 20', function (): void {
    // --- Arrange ---
    $base = [10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20];
    $candidate = [30, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40];

    // --- Act ---
    $result = MannWhitneyU::test($base, $candidate);

    // --- Assert ---
    expect($result['exact'])->toBeFalse();
    expect($result['u'])->toBe(0.0);
    expect($result['p_value'])->toBeLessThan(0.0002);
});
