<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

readonly class StopResult
{
    public function __construct(
        public bool $cleanExit,
        public ?int $exitCode,
        public float $elapsedSeconds,
        public int $orphansKilled,
        public string $stdout,
        public string $stderr,
    ) {}
}
