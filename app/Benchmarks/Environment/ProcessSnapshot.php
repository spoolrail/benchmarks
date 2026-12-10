<?php

declare(strict_types=1);

namespace App\Benchmarks\Environment;

use RuntimeException;

readonly class ProcessSnapshot
{
    /**
     * @param  list<ProcessSample>  $samples
     */
    public function __construct(
        public int $rootPid,
        public int $capturedAtNanoseconds,
        private array $samples,
    ) {
        if (! in_array($rootPid, array_column($samples, 'pid'), true)) {
            throw new RuntimeException("Process $rootPid is absent from its process-tree snapshot.");
        }
    }

    public static function fromPsOutput(
        int $rootPid,
        string $output,
        ?int $capturedAtNanoseconds = null,
    ): self {
        $processes = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)\s+(\S+)\s*$/', $line, $matches) !== 1) {
                throw new RuntimeException("Could not parse process sample [$line].");
            }

            $pid = (int) $matches[1];
            $processes[$pid] = new ProcessSample(
                $pid,
                (int) $matches[2],
                (int) $matches[3] * 1_024,
                self::parseCpuTime($matches[4]),
            );
        }

        if (! isset($processes[$rootPid])) {
            throw new RuntimeException("Process $rootPid is absent from the operating-system process table.");
        }

        $tree = [$rootPid => $processes[$rootPid]];

        do {
            $foundDescendant = false;

            foreach ($processes as $pid => $process) {
                if (isset($tree[$pid]) || ! isset($tree[$process->parentPid])) {
                    continue;
                }

                $tree[$pid] = $process;
                $foundDescendant = true;
            }
        } while ($foundDescendant);

        ksort($tree);

        $capturedAt = $capturedAtNanoseconds ?? hrtime(true);

        if (! is_int($capturedAt)) {
            throw new RuntimeException('The monotonic clock exceeds the supported integer range.');
        }

        return new self(
            $rootPid,
            $capturedAt,
            array_values($tree),
        );
    }

    /**
     * @param  array<int, int>  $physicalBytesByPid
     */
    public function withPhysicalMemory(array $physicalBytesByPid): self
    {
        return new self(
            $this->rootPid,
            $this->capturedAtNanoseconds,
            array_map(
                static fn (ProcessSample $sample): ProcessSample => $sample->withPhysicalBytes(
                    $physicalBytesByPid[$sample->pid] ?? null,
                ),
                $this->samples,
            ),
        );
    }

    public function root(): ProcessSample
    {
        foreach ($this->samples as $sample) {
            if ($sample->pid === $this->rootPid) {
                return $sample;
            }
        }

        throw new RuntimeException("Process {$this->rootPid} is absent from its process-tree snapshot.");
    }

    /**
     * @return list<ProcessSample>
     */
    public function workers(): array
    {
        return array_values(array_filter(
            $this->samples,
            fn (ProcessSample $sample): bool => $sample->pid !== $this->rootPid,
        ));
    }

    /**
     * @return list<int>
     */
    public function pids(): array
    {
        return array_map(
            static fn (ProcessSample $sample): int => $sample->pid,
            $this->samples,
        );
    }

    public function processCount(): int
    {
        return count($this->samples);
    }

    public function totalRssBytes(): int
    {
        return array_sum(array_column($this->samples, 'rssBytes'));
    }

    public function averageWorkerRssBytes(): int
    {
        $workers = $this->workers();

        if ($workers === []) {
            throw new RuntimeException('The process-tree snapshot has no workers.');
        }

        return (int) round(array_sum(array_column($workers, 'rssBytes')) / count($workers));
    }

    public function totalCpuSeconds(): float
    {
        return array_sum(array_column($this->samples, 'cpuSeconds'));
    }

    public function workerCpuSeconds(): float
    {
        return array_sum(array_column($this->workers(), 'cpuSeconds'));
    }

    public function cpuDeltaSeconds(self $before): float
    {
        return max(0.0, $this->totalCpuSeconds() - $before->totalCpuSeconds());
    }

    public function cpuDeltaMicroseconds(self $before): float
    {
        return $this->cpuDeltaSeconds($before) * 1_000_000.0;
    }

    public function workerCpuDeltaMicroseconds(self $before): float
    {
        return max(0.0, $this->workerCpuSeconds() - $before->workerCpuSeconds()) * 1_000_000.0;
    }

    public function totalPhysicalBytes(): ?int
    {
        $physical = array_column($this->samples, 'physicalBytes');

        return in_array(null, $physical, true) ? null : array_sum($physical);
    }

    public function averageWorkerPhysicalBytes(): ?int
    {
        $physical = array_column($this->workers(), 'physicalBytes');

        if ($physical === [] || in_array(null, $physical, true)) {
            return null;
        }

        return (int) round(array_sum($physical) / count($physical));
    }

    public function hasSameProcesses(self $other): bool
    {
        return $this->pids() === $other->pids();
    }

    private static function parseCpuTime(string $value): float
    {
        $days = 0;

        if (str_contains($value, '-')) {
            [$dayValue, $value] = explode('-', $value, 2);

            if (! ctype_digit($dayValue)) {
                throw new RuntimeException("Could not parse process CPU time [$value].");
            }

            $days = (int) $dayValue;
        }

        $parts = explode(':', $value);

        if (count($parts) === 2) {
            [$minutes, $seconds] = $parts;
            $hours = 0;
        } elseif (count($parts) === 3) {
            [$hours, $minutes, $seconds] = $parts;
        } else {
            throw new RuntimeException("Could not parse process CPU time [$value].");
        }

        if (! ctype_digit((string) $hours)
            || ! ctype_digit($minutes)
            || ! is_numeric($seconds)) {
            throw new RuntimeException("Could not parse process CPU time [$value].");
        }

        return $days * 86_400
            + (int) $hours * 3_600
            + (int) $minutes * 60
            + (float) $seconds;
    }
}
