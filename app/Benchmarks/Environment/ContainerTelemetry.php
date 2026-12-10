<?php

declare(strict_types=1);

namespace App\Benchmarks\Environment;

use Symfony\Component\Process\Process;

class ContainerTelemetry
{
    public const float CORE_SATURATION_PERCENT = 90.0;

    public const string DEFAULT_COMPOSE_PROJECT = 'spoolrail-benchmarks';

    /** @var list<string>|null */
    private static ?array $runningContainersCache = null;

    /**
     * Resolve Docker Compose service names to concrete running container names.
     *
     * @param  list<string>  $services
     * @param  list<string>|null  $runningContainers
     * @return list<string>
     */
    public static function resolveContainers(array $services, ?array $runningContainers = null): array
    {
        $running = $runningContainers ?? self::runningContainers();
        $lookup = array_fill_keys($running, true);
        $resolved = [];

        foreach ($services as $service) {
            $defaultName = self::DEFAULT_COMPOSE_PROJECT."-$service-1";
            $candidates = [
                $defaultName,
                "spoolrail-$service-1",
                ...($service === 'pubsub' ? ['spoolrail-gcloud-1'] : []),
                $service,
            ];

            $matched = null;
            foreach ($candidates as $candidate) {
                if (isset($lookup[$candidate])) {
                    $matched = $candidate;
                    break;
                }
            }

            if ($matched === null) {
                $suffix = "-$service-1";
                foreach ($running as $containerName) {
                    if (str_ends_with($containerName, $suffix)) {
                        $matched = $containerName;
                        break;
                    }
                }
            }

            $resolved[] = $matched ?? $defaultName;
        }

        return $resolved;
    }

    public static function resetContainerCache(): void
    {
        self::$runningContainersCache = null;
    }

    /**
     * Sample CPU % and memory usage for the given Docker container names via `docker stats --no-stream`.
     *
     * @param  list<string>  $containerNames
     * @return array<string, array{name: string, cpu_percent: float, mem_usage: string}>
     */
    public function sampleContainers(array $containerNames): array
    {
        if ($containerNames === []) {
            return [];
        }

        $process = new Process([
            'docker',
            'stats',
            '--no-stream',
            '--format',
            "{{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}",
            ...$containerNames,
        ]);
        $process->setTimeout(15);
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        return self::parseDockerStatsOutput($process->getOutput());
    }

    /**
     * Read cumulative CPU seconds for a container from cgroup v2 (`cpu.stat`) or v1 (`cpuacct.usage`).
     */
    public function containerCpuSeconds(string $containerName): ?float
    {
        $process = new Process([
            'docker',
            'exec',
            $containerName,
            'sh',
            '-c',
            'cat /sys/fs/cgroup/cpu.stat 2>/dev/null || cat /sys/fs/cgroup/cpuacct/cpuacct.usage 2>/dev/null',
        ]);
        $process->setTimeout(10);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        return self::parseCgroupCpuSeconds($process->getOutput());
    }

    /**
     * Parse tab-separated `docker stats --no-stream --format "{{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}"` output.
     *
     * @return array<string, array{name: string, cpu_percent: float, mem_usage: string}>
     */
    public static function parseDockerStatsOutput(string $output): array
    {
        $stats = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            $trimmed = trim($line);

            if ($trimmed === '') {
                continue;
            }

            $parts = explode("\t", $trimmed);

            if (count($parts) < 2) {
                continue;
            }

            $name = trim($parts[0]);
            $cpuRaw = rtrim(trim($parts[1]), '%');
            $memUsage = isset($parts[2]) ? trim($parts[2]) : '';

            if ($name === '' || ! is_numeric($cpuRaw)) {
                continue;
            }

            $stats[$name] = [
                'name' => $name,
                'cpu_percent' => (float) $cpuRaw,
                'mem_usage' => $memUsage,
            ];
        }

        return $stats;
    }

    /**
     * Parse CPU seconds from cgroup v2 `cpu.stat` (`usage_usec <int>`) or cgroup v1 `cpuacct.usage` (nanoseconds).
     */
    public static function parseCgroupCpuSeconds(string $content): ?float
    {
        if (preg_match('/^usage_usec\s+(\d+)\s*$/m', $content, $matches) === 1) {
            return ((float) $matches[1]) / 1_000_000.0;
        }

        $trimmed = trim($content);

        if ($trimmed !== '' && ctype_digit($trimmed)) {
            return ((float) $trimmed) / 1_000_000_000.0;
        }

        return null;
    }

    /**
     * Determine whether an emulator container saturated CPU or exceeded PHP worker CPU.
     */
    public static function isEmulatorBound(
        float $emulatorCpuSeconds,
        float $phpWorkerCpuSeconds,
        ?float $emulatorCpuPercent = null,
        float $coreSaturationThresholdPercent = self::CORE_SATURATION_PERCENT,
    ): bool {
        if ($emulatorCpuSeconds > 0.0 && $emulatorCpuSeconds >= $phpWorkerCpuSeconds) {
            return true;
        }

        return $emulatorCpuPercent !== null && $emulatorCpuPercent >= $coreSaturationThresholdPercent;
    }

    /**
     * Produce a structured emulator-bound assessment for artifact reporting and verdict classification.
     *
     * @return array{
     *     emulator_bound: bool,
     *     reason: string|null,
     *     container: string,
     *     emulator_cpu_seconds: float,
     *     php_worker_cpu_seconds: float,
     *     emulator_cpu_percent: float|null
     * }
     */
    public static function assessEmulatorBound(
        string $containerName,
        float $emulatorCpuSeconds,
        float $phpWorkerCpuSeconds,
        ?float $emulatorCpuPercent = null,
        float $coreSaturationThresholdPercent = self::CORE_SATURATION_PERCENT,
    ): array {
        $bound = self::isEmulatorBound(
            $emulatorCpuSeconds,
            $phpWorkerCpuSeconds,
            $emulatorCpuPercent,
            $coreSaturationThresholdPercent,
        );

        $reason = null;

        if ($bound) {
            if ($emulatorCpuSeconds > 0.0 && $emulatorCpuSeconds >= $phpWorkerCpuSeconds) {
                $reason = sprintf(
                    'emulator-bound (wall-clock inconclusive): container %s used %.3fs CPU >= PHP worker %.3fs CPU',
                    $containerName,
                    $emulatorCpuSeconds,
                    $phpWorkerCpuSeconds,
                );
            } else {
                $reason = sprintf(
                    'emulator-bound (wall-clock inconclusive): container %s saturated CPU at %.1f%%',
                    $containerName,
                    $emulatorCpuPercent ?? 0.0,
                );
            }
        }

        return [
            'emulator_bound' => $bound,
            'reason' => $reason,
            'container' => $containerName,
            'emulator_cpu_seconds' => $emulatorCpuSeconds,
            'php_worker_cpu_seconds' => $phpWorkerCpuSeconds,
            'emulator_cpu_percent' => $emulatorCpuPercent,
        ];
    }

    /**
     * @return list<string>
     */
    private static function runningContainers(): array
    {
        if (self::$runningContainersCache !== null) {
            return self::$runningContainersCache;
        }

        $process = new Process(['docker', 'ps', '--format', '{{.Names}}']);
        $process->setTimeout(3);
        $process->run();

        if (! $process->isSuccessful()) {
            return self::$runningContainersCache = [];
        }

        $names = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $line) {
            $name = trim($line);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return self::$runningContainersCache = $names;
    }
}
