<?php

declare(strict_types=1);

namespace App\Benchmarks\Stats;

enum Verdict: string
{
    case Faster = 'faster';
    case Smaller = 'smaller';
    case Slower = 'slower';
    case Larger = 'larger';
    case NoMeasurableDifference = 'no measurable difference';
    case Inconclusive = 'inconclusive';

    public function label(): string
    {
        return match ($this) {
            self::Faster => 'Faster',
            self::Smaller => 'Smaller',
            self::Slower => 'Slower',
            self::Larger => 'Larger',
            self::NoMeasurableDifference => 'No measurable difference',
            self::Inconclusive => 'Inconclusive',
        };
    }

    public function isDecisive(): bool
    {
        return match ($this) {
            self::Faster, self::Smaller, self::Slower, self::Larger => true,
            self::NoMeasurableDifference, self::Inconclusive => false,
        };
    }
}
