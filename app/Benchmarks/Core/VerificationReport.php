<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

readonly class VerificationReport
{
    /**
     * @param  list<VerificationGate>  $gates
     */
    public function __construct(
        public array $gates = [],
    ) {}

    public function passed(): bool
    {
        foreach ($this->gates as $gate) {
            if ($gate->fatal && ! $gate->passed) {
                return false;
            }
        }

        return true;
    }

    public function allPassed(): bool
    {
        foreach ($this->gates as $gate) {
            if (! $gate->passed) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    public function failureReasons(bool $fatalOnly = true): array
    {
        $reasons = [];

        foreach ($this->gates as $gate) {
            if ($gate->passed) {
                continue;
            }

            if ($fatalOnly && ! $gate->fatal) {
                continue;
            }

            $reasons[] = $gate->detail !== ''
                ? "{$gate->name}: {$gate->detail}"
                : $gate->name;
        }

        return $reasons;
    }
}
