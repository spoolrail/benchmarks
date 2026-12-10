<?php

declare(strict_types=1);

use App\Benchmarks\Stats\SampleStats;

test('computes count, min, median, max, mean, p95, p99, and spread percent', function (): void {
    // --- Arrange ---
    $values = [100.0, 110.0, 105.0, 120.0, 115.0];

    // --- Act ---
    $stats = SampleStats::fromValues($values);

    // --- Assert ---
    expect($stats->count)->toBe(5);
    expect($stats->min)->toBe(100.0);
    expect($stats->median)->toBe(110.0);
    expect($stats->max)->toBe(120.0);
    expect($stats->mean)->toBe(110.0);
    expect(round($stats->p95, 2))->toBe(119.0);
    expect(round($stats->p99, 2))->toBe(119.8);
    expect(round($stats->spreadPercent, 2))->toBe(18.18);
});

test('computes exact median for even sample counts', function (): void {
    $stats = SampleStats::fromValues([10.0, 20.0, 30.0, 40.0]);

    expect($stats->median)->toBe(25.0);
    expect($stats->mean)->toBe(25.0);
});

test('throws when computing SampleStats on an empty list', function (): void {
    expect(static fn () => SampleStats::fromValues([]))->toThrow(InvalidArgumentException::class);
});
