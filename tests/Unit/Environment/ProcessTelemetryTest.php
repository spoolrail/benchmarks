<?php

declare(strict_types=1);

use App\Benchmarks\Environment\ProcessSnapshot;
use App\Benchmarks\Environment\ProcessTelemetry;

test('parses process tree snapshots, D-HH:MM:SS CPU times, and CPU deltas', function (): void {
    // --- Arrange ---
    $beforeTable = <<<'PS'
      103   102    512 1-02:03:04.50
      999     1   9000 00:10.00
      101   100   2048 00:00.25
      100     1   1024 00:01.50
      102   100   3072 01:02:03
    PS;

    $afterTable = <<<'PS'
      103   102    512 1-02:03:05.50
      999     1   9000 00:12.00
      101   100   2048 00:00.75
      100     1   1024 00:01.75
      102   100   3072 01:02:03.50
    PS;

    // --- Act ---
    $before = ProcessSnapshot::fromPsOutput(100, $beforeTable, 100);
    $after = ProcessSnapshot::fromPsOutput(100, $afterTable, 200)
        ->withPhysicalMemory([
            100 => 1_000_000,
            101 => 2_000_000,
            102 => 3_000_000,
            103 => 4_000_000,
        ]);

    // --- Assert ---
    expect($before->pids())->toBe([100, 101, 102, 103]);
    expect($after->hasSameProcesses($before))->toBeTrue();
    expect($after->totalRssBytes())->toBe(6_815_744);
    expect($after->totalPhysicalBytes())->toBe(10_000_000);
    expect($after->cpuDeltaSeconds($before))->toBe(2.25);
    expect($after->cpuDeltaMicroseconds($before))->toBe(2_250_000.0);
    expect($after->workerCpuDeltaMicroseconds($before))->toBe(2_000_000.0);
});

test('computes getrusage user plus sys microseconds and per-message CPU cost', function (): void {
    // --- Arrange ---
    $usage = [
        'ru_utime.tv_sec' => 2,
        'ru_utime.tv_usec' => 250_000,
        'ru_stime.tv_sec' => 1,
        'ru_stime.tv_usec' => 500_000,
    ];

    // --- Act ---
    $totalUs = ProcessTelemetry::cpuMicrosecondsFromUsage($usage);
    $perMessage = ProcessTelemetry::cpuMicrosecondsPerMessage((float) $totalUs, 10_000);

    // --- Assert ---
    expect($totalUs)->toBe(3_750_000);
    expect($perMessage)->toBe(375.0);
});

test('reads current process CPU microseconds without error', function (): void {
    $telemetry = new ProcessTelemetry;

    expect($telemetry->currentProcessCpuMicroseconds())->toBeGreaterThanOrEqual(0);
});
