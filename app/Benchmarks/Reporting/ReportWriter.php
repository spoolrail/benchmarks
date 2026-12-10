<?php

declare(strict_types=1);

namespace App\Benchmarks\Reporting;

use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\Suite;
use Carbon\CarbonImmutable;
use RuntimeException;

class ReportWriter
{
    public function __construct(
        private readonly ?string $baseDirectory = null,
    ) {}

    public function directory(): string
    {
        if ($this->baseDirectory !== null) {
            return rtrim($this->baseDirectory, '/');
        }

        return storage_path('benchmarks');
    }

    public function filename(
        Suite $suite,
        Driver $driver,
        ?string $label = null,
        bool $comparison = false,
        ?CarbonImmutable $timestamp = null,
    ): string {
        $time = ($timestamp ?? CarbonImmutable::now('UTC'))->utc()->format('Ymd-His');
        $parts = [$time];

        if ($comparison) {
            $parts[] = 'compare';
        }

        $parts[] = $suite->value;
        $parts[] = $driver->value;

        $sanitizedLabel = self::sanitizeLabel($label);
        if ($sanitizedLabel !== null) {
            $parts[] = $sanitizedLabel;
        }

        return implode('-', $parts).'.md';
    }

    public function writeRun(
        RunArtifact $artifact,
        string $markdown,
        ?CarbonImmutable $timestamp = null,
    ): string {
        return $this->write(
            $this->filename($artifact->suite, $artifact->driver, $artifact->label, false, $timestamp),
            $markdown,
        );
    }

    public function writeComparison(
        ComparisonArtifact $artifact,
        string $markdown,
        ?string $label = null,
        ?CarbonImmutable $timestamp = null,
    ): string {
        return $this->write(
            $this->filename($artifact->suite, $artifact->driver, $label ?? $artifact->config->label, true, $timestamp),
            $markdown,
        );
    }

    private function write(string $filename, string $markdown): string
    {
        $dir = $this->directory();

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Could not create benchmark report directory [$dir].");
        }

        $path = "{$dir}/{$filename}";

        if (file_put_contents($path, $markdown) === false) {
            throw new RuntimeException("Could not write benchmark report to [$path].");
        }

        return $path;
    }

    private static function sanitizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $cleaned = strtolower(trim($label));
        $cleaned = preg_replace('/[^a-z0-9]+/', '-', $cleaned) ?? '';
        $cleaned = trim($cleaned, '-');

        return $cleaned !== '' ? $cleaned : null;
    }
}
