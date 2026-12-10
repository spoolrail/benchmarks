<?php

declare(strict_types=1);

namespace App\Benchmarks\Environment;

readonly class ProcessSample
{
    public function __construct(
        public int $pid,
        public int $parentPid,
        public int $rssBytes,
        public float $cpuSeconds,
        public ?int $physicalBytes = null,
    ) {}

    public function withPhysicalBytes(?int $physicalBytes): self
    {
        return new self(
            $this->pid,
            $this->parentPid,
            $this->rssBytes,
            $this->cpuSeconds,
            $physicalBytes,
        );
    }
}
