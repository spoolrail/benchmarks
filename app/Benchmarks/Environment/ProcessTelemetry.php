<?php

declare(strict_types=1);

namespace App\Benchmarks\Environment;

use RuntimeException;
use Symfony\Component\Process\Process;

class ProcessTelemetry
{
    /**
     * Capture a process-tree snapshot via `ps`.
     *
     * IMPORTANT: Physical memory capture (`footprint` on macOS, `smaps_rollup` PSS on Linux)
     * pauses or inspects target processes and MUST only be enabled outside timed benchmark
     * windows to avoid observer-effect distortion.
     */
    public function snapshot(int $rootPid, bool $capturePhysicalMemory = false): ProcessSnapshot
    {
        $snapshot = ProcessSnapshot::fromPsOutput(
            $rootPid,
            $this->processTable('pid=,ppid=,rss=,time='),
            hrtime(true),
        );

        if (! $capturePhysicalMemory) {
            return $snapshot;
        }

        $physical = [];

        foreach ($snapshot->pids() as $pid) {
            $bytes = $this->physicalMemoryBytes($pid);

            if ($bytes !== null) {
                $physical[$pid] = $bytes;
            }
        }

        return $snapshot->withPhysicalMemory($physical);
    }

    /**
     * Capture a snapshot including OS physical memory (macOS footprint / Linux PSS).
     * Call strictly after a timed window ends.
     */
    public function snapshotWithPhysicalMemory(int $rootPid): ProcessSnapshot
    {
        return $this->snapshot($rootPid, capturePhysicalMemory: true);
    }

    /**
     * Return the current PHP process cumulative user + system CPU time in microseconds.
     */
    public function currentProcessCpuMicroseconds(): int
    {
        $usage = getrusage(0);

        if (! is_array($usage)) {
            throw new RuntimeException('Could not read process CPU usage via getrusage().');
        }

        return self::cpuMicrosecondsFromUsage($usage);
    }

    /**
     * Compute user + system CPU microseconds from a getrusage() array.
     *
     * @param  array<array-key, mixed>  $usage
     */
    public static function cpuMicrosecondsFromUsage(array $usage): int
    {
        $userSec = self::intUsageField($usage, 'ru_utime.tv_sec');
        $userUsec = self::intUsageField($usage, 'ru_utime.tv_usec');
        $sysSec = self::intUsageField($usage, 'ru_stime.tv_sec');
        $sysUsec = self::intUsageField($usage, 'ru_stime.tv_usec');

        return ($userSec + $sysSec) * 1_000_000 + $userUsec + $sysUsec;
    }

    /**
     * Compute PHP CPU microseconds per processed message.
     */
    public static function cpuMicrosecondsPerMessage(float $cpuMicroseconds, int $messageCount): float
    {
        if ($messageCount <= 0) {
            return 0.0;
        }

        return max(0.0, $cpuMicroseconds) / $messageCount;
    }

    /**
     * @param  list<int>  $pids
     * @return list<int>
     */
    public function runningPids(array $pids): array
    {
        // Zombies have exited and cannot consume, even if their parent has not reaped them.
        preg_match_all('/^\s*(\d+)\s+([^Z\s]\S*)\s*$/m', $this->processTable('pid=,stat='), $matches);

        return array_values(array_intersect($pids, array_map('intval', $matches[1])));
    }

    public function physicalMemoryMetric(): ?string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'macOS physical footprint',
            'Linux' => 'Linux proportional set size',
            default => null,
        };
    }

    private function processTable(string $columns): string
    {
        $process = new Process(['ps', '-axo', $columns]);
        $process->setTimeout(10);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not read the operating-system process table. '.$process->getErrorOutput());
        }

        return $process->getOutput();
    }

    private function physicalMemoryBytes(int $pid): ?int
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => $this->macOsFootprint($pid),
            'Linux' => $this->linuxProportionalSetSize($pid),
            default => null,
        };
    }

    private function macOsFootprint(int $pid): ?int
    {
        $process = new Process([
            'footprint',
            '--pid',
            (string) $pid,
            '--format',
            'bytes',
            '--noCategories',
        ]);
        $process->setTimeout(10);
        $process->run();

        if (! $process->isSuccessful()
            || preg_match('/Footprint:\s+([\d,]+)\s+B\b/', $process->getOutput(), $matches) !== 1) {
            return null;
        }

        return (int) str_replace(',', '', $matches[1]);
    }

    private function linuxProportionalSetSize(int $pid): ?int
    {
        $path = "/proc/$pid/smaps_rollup";
        $contents = is_readable($path) ? file_get_contents($path) : false;

        if (! is_string($contents)
            || preg_match('/^Pss:\s+(\d+)\s+kB$/m', $contents, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1] * 1_024;
    }

    /**
     * @param  array<array-key, mixed>  $usage
     */
    private static function intUsageField(array $usage, string $key): int
    {
        $value = $usage[$key] ?? 0;

        return is_int($value) ? $value : 0;
    }
}
