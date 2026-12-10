<?php

declare(strict_types=1);

use App\Benchmarks\Stats\Verdict;
use App\Benchmarks\Stats\VerdictClassifier;

test('classifies separated throughput improvement as faster and regression as slower', function (): void {
    // --- Arrange ---
    $classifier = new VerdictClassifier;
    $low = [1_000.0, 1_010.0, 1_020.0, 1_030.0, 1_040.0];
    $high = [1_400.0, 1_410.0, 1_420.0, 1_430.0, 1_440.0];

    // --- Act ---
    $faster = $classifier->classify('consume throughput', 'msg/s', true, $low, $high, 'throughput');
    $slower = $classifier->classify('consume throughput', 'msg/s', true, $high, $low, 'throughput');

    // --- Assert ---
    expect($faster->verdict)->toBe(Verdict::Faster);
    expect($faster->absoluteDelta)->toBe(400.0);
    expect(round($faster->percentDelta, 2))->toBe(39.22);
    expect($faster->rangesOverlap)->toBeFalse();
    expect(round($faster->pValue, 4))->toBe(0.0079);

    expect($slower->verdict)->toBe(Verdict::Slower);
    expect($slower->absoluteDelta)->toBe(-400.0);
});

test('classifies memory reductions as smaller and increases as larger', function (): void {
    // --- Arrange ---
    $classifier = new VerdictClassifier;
    $highMem = [60.0, 61.0, 62.0, 63.0, 64.0];
    $lowMem = [40.0, 41.0, 42.0, 43.0, 44.0];

    // --- Act ---
    $smaller = $classifier->classify('physical footprint', 'MiB', false, $highMem, $lowMem, 'memory');
    $larger = $classifier->classify('physical footprint', 'MiB', false, $lowMem, $highMem, 'memory');

    // --- Assert ---
    expect($smaller->verdict)->toBe(Verdict::Smaller);
    expect($larger->verdict)->toBe(Verdict::Larger);
});

test('classifies noisy overlapping samples as no measurable difference', function (): void {
    // --- Arrange ---
    $classifier = new VerdictClassifier;
    $base = [100.0, 102.0, 104.0, 106.0, 112.0];
    $candidate = [105.0, 108.0, 110.0, 114.0, 116.0];

    // --- Act ---
    $result = $classifier->classify('p95 interval', 'ms', false, $base, $candidate, 'latency');

    // --- Assert ---
    expect($result->rangesOverlap)->toBeTrue();
    expect($result->pValue)->toBeGreaterThan(0.05);
    expect($result->verdict)->toBe(Verdict::NoMeasurableDifference);
});

test('forces inconclusive with explicit gaps when discipline checks fail', function (): void {
    // --- Arrange ---
    $classifier = new VerdictClassifier;
    $low = [1_000.0, 1_010.0, 1_020.0, 1_030.0, 1_040.0];
    $high = [1_400.0, 1_410.0, 1_420.0, 1_430.0, 1_440.0];

    // --- Act ---
    $tooFewRuns = $classifier->classify('throughput', 'msg/s', true, [1_000.0, 1_010.0], [1_400.0, 1_410.0], 'throughput');
    $gateFailed = $classifier->classify('throughput', 'msg/s', true, $low, $high, 'throughput', verificationPassed: false, verificationFailureReasons: ['handoff_locks mismatch']);
    $contended = $classifier->classify('throughput', 'msg/s', true, $low, $high, 'throughput', hostContentionDetected: true);
    $emulatorWallClock = $classifier->classify('throughput', 'msg/s', true, $low, $high, 'throughput', emulatorBound: true);
    $emulatorPhpCpu = $classifier->classify('php cpu', 'us/msg', false, $high, $low, 'cpu_time', emulatorBound: true);
    $missingLimiter = $classifier->classify('throughput', 'msg/s', true, $low, $high, 'throughput', limiterIdentified: false);

    // --- Assert ---
    expect($tooFewRuns->verdict)->toBe(Verdict::Inconclusive);
    expect($tooFewRuns->inconclusiveReasons[0])->toContain('fewer than 5 runs per side');

    expect($gateFailed->verdict)->toBe(Verdict::Inconclusive);
    expect($gateFailed->inconclusiveReasons[0])->toContain('handoff_locks mismatch');

    expect($contended->verdict)->toBe(Verdict::Inconclusive);
    expect($contended->inconclusiveReasons[0])->toContain('host contention');

    expect($emulatorWallClock->verdict)->toBe(Verdict::Inconclusive);
    expect($emulatorWallClock->inconclusiveReasons[0])->toContain('emulator-bound (wall-clock inconclusive)');

    expect($emulatorPhpCpu->verdict)->toBe(Verdict::Faster);

    expect($missingLimiter->verdict)->toBe(Verdict::Inconclusive);
    expect($missingLimiter->inconclusiveReasons[0])->toContain('limiter');
});
