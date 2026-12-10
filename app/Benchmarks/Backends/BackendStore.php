<?php

declare(strict_types=1);

namespace App\Benchmarks\Backends;

use App\Benchmarks\Core\VerificationGate;

interface BackendStore
{
    public function reset(): void;

    public function queueLength(string $queue): int;

    public function verifyHandoffLocks(int $expectedCount, string $prefix): VerificationGate;

    /**
     * Collect backend-specific limiter profiling data (e.g. Redis commandstats or MySQL query/EXPLAIN summary).
     *
     * @return array<string, mixed>
     */
    public function collectLimiterProfile(): array;
}
