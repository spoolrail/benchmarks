<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use InvalidArgumentException;

readonly class RunConfig
{
    /**
     * @param  list<int>  $payloadBytes
     * @param  list<int>  $prefetchValues
     * @param  list<int>  $subscriptions
     */
    public function __construct(
        public Suite $suite,
        public Driver $driver,
        public int $runs = 5,
        public bool $quick = false,
        public int $durationSeconds = 60,
        public int $warmupSeconds = 5,
        public array $payloadBytes = [100],
        public array $prefetchValues = [1, 10, 100],
        public string $cacheStore = 'redis',
        public string $redisClient = 'phpredis',
        public array $subscriptions = [1, 5, 10, 25],
        public int $activeSubscriptions = 7,
        public int $processes = 3,
        public int $soakSeconds = 30,
        public int $handoffDelayUs = 0,
        public ?string $label = null,
        public bool $profile = false,
        public bool $opcacheCli = true,
        public string $jit = 'disable',
    ) {
        if ($runs < 1) {
            throw new InvalidArgumentException('Run count must be at least 1.');
        }
        if ($durationSeconds < 1) {
            throw new InvalidArgumentException('Duration seconds must be at least 1.');
        }
        if ($warmupSeconds < 0) {
            throw new InvalidArgumentException('Warmup seconds must be non-negative.');
        }
        if ($processes < 1) {
            throw new InvalidArgumentException('Process count must be at least 1.');
        }
        if ($soakSeconds < 0) {
            throw new InvalidArgumentException('Soak seconds must be non-negative.');
        }
        if ($handoffDelayUs < 0) {
            throw new InvalidArgumentException('Handoff delay must be non-negative.');
        }
    }
}
