<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;

interface DriverAdapter
{
    public function driver(): Driver;

    public function verifyAvailable(): void;

    /**
     * Prepare isolated broker/emulator state for a single run and return
     * environment overrides and driver context needed by subprocesses.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function prepareIsolatedEnvironment(string $runId, array $options = []): array;

    /**
     * Clean up broker/emulator resources provisioned by prepareIsolatedEnvironment().
     *
     * @param  array<string, mixed>  $context
     */
    public function cleanupEnvironment(array $context): void;

    /**
     * Seed an untimed backlog on the target topic and return the actual published count.
     *
     * @param  array<string, mixed>  $context
     */
    public function seedBacklog(array $context, string $topic, int $count, int $payloadBytes): int;

    /**
     * Publish messages through the supported driver path and return timing and RPC metrics.
     *
     * @param  array<string, mixed>  $context
     * @return array{
     *     published: int,
     *     elapsed_seconds: float,
     *     rpc_count: int,
     *     latencies_ms: list<float>
     * }
     */
    public function publishBatchOrSingle(array $context, string $topic, int $count, int $payloadBytes): array;

    /**
     * Inspect ready and unacknowledged counts for a subscription queue.
     *
     * @param  array<string, mixed>  $context
     */
    public function inspectQueueState(array $context, string $subscription): QueueState;

    /**
     * Return Docker container names backing this driver for telemetry and provenance.
     *
     * @return list<string>
     */
    public function containerNames(): array;
}
