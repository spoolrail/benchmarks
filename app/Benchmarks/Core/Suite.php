<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

enum Suite: string
{
    case Throughput = 'throughput';
    case Runtime = 'runtime';
    case Resources = 'resources';
    case Memory = 'memory';
    case Outbox = 'outbox';

    public function label(): string
    {
        return match ($this) {
            self::Throughput => 'Throughput',
            self::Runtime => 'Consumer Runtime',
            self::Resources => 'Consumer Resources',
            self::Memory => 'Consumer Memory',
            self::Outbox => 'Outbox',
        };
    }
}
