<?php

declare(strict_types=1);

use App\Benchmarks\Environment\ContainerTelemetry;

test('resolves Docker Compose service names to concrete running container names', function (): void {
    $resolved = ContainerTelemetry::resolveContainers(
        ['rabbitmq1', 'aws', 'pubsub', 'redis'],
        ['spoolrail-benchmarks-rabbitmq1-1', 'spoolrail-aws-1', 'spoolrail-gcloud-1'],
    );

    expect($resolved)->toBe([
        'spoolrail-benchmarks-rabbitmq1-1',
        'spoolrail-aws-1',
        'spoolrail-gcloud-1',
        'spoolrail-benchmarks-redis-1',
    ]);
});

test('parses docker stats output into keyed CPU and memory entries', function (): void {
    // --- Arrange ---
    $output = <<<'STATS'
    benchmarks-ministack-1	98.45%	112.4MiB / 7.775GiB
    benchmarks-redis-1	12.30%	18.2MiB / 7.775GiB
    STATS;

    // --- Act ---
    $parsed = ContainerTelemetry::parseDockerStatsOutput($output);

    // --- Assert ---
    expect($parsed)->toHaveKeys(['benchmarks-ministack-1', 'benchmarks-redis-1']);
    expect($parsed['benchmarks-ministack-1']['cpu_percent'])->toBe(98.45);
    expect($parsed['benchmarks-ministack-1']['mem_usage'])->toBe('112.4MiB / 7.775GiB');
    expect($parsed['benchmarks-redis-1']['cpu_percent'])->toBe(12.3);
});

test('parses cgroup v2 cpu.stat and cgroup v1 cpuacct.usage into seconds', function (): void {
    $cgroupV2 = <<<'STAT'
    usage_usec 14502500
    user_usec 11200000
    system_usec 3302500
    STAT;

    expect(ContainerTelemetry::parseCgroupCpuSeconds($cgroupV2))->toBe(14.5025);
    expect(ContainerTelemetry::parseCgroupCpuSeconds("9250000000\n"))->toBe(9.25);
    expect(ContainerTelemetry::parseCgroupCpuSeconds('invalid'))->toBeNull();
});

test('flags emulator-bound runs when emulator CPU meets or exceeds PHP worker CPU or saturates a core', function (): void {
    // --- Act ---
    $boundByCpu = ContainerTelemetry::assessEmulatorBound('ministack', 12.4, 8.2, 65.0);
    $boundBySaturation = ContainerTelemetry::assessEmulatorBound('pubsub-emulator', 3.0, 5.0, 94.5);
    $phpBound = ContainerTelemetry::assessEmulatorBound('ministack', 2.1, 8.5, 25.0);

    // --- Assert ---
    expect($boundByCpu['emulator_bound'])->toBeTrue();
    expect($boundByCpu['reason'])->toContain('emulator-bound (wall-clock inconclusive)');

    expect($boundBySaturation['emulator_bound'])->toBeTrue();
    expect($boundBySaturation['reason'])->toContain('emulator-bound (wall-clock inconclusive)');

    expect($phpBound['emulator_bound'])->toBeFalse();
    expect($phpBound['reason'])->toBeNull();
});
