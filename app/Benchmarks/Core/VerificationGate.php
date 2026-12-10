<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

readonly class VerificationGate
{
    public function __construct(
        public string $name,
        public bool $passed,
        public string $detail = '',
        public bool $fatal = true,
    ) {}

    public static function pass(string $name, string $detail = '', bool $fatal = true): self
    {
        return new self(
            name: $name,
            passed: true,
            detail: $detail,
            fatal: $fatal,
        );
    }

    public static function fail(string $name, string $detail, bool $fatal = true): self
    {
        return new self(
            name: $name,
            passed: false,
            detail: $detail,
            fatal: $fatal,
        );
    }
}
