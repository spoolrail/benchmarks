<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use InvalidArgumentException;

readonly class QueueState
{
    public function __construct(
        public int $ready,
        public int $unacknowledged,
        public ?float $containerCpuSeconds = null,
    ) {
        if ($ready < 0 || $unacknowledged < 0) {
            throw new InvalidArgumentException('Queue counts must be non-negative.');
        }
    }
}
