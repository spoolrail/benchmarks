<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use App\Benchmarks\Backends\BackendStore;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Environment\ProcessSnapshot;
use App\Benchmarks\Environment\ProcessTelemetry;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class SpoolrailProcess
{
    private const int MAX_BUFFER_BYTES = 65_536;

    private string $stdout = '';

    private string $stderr = '';

    private function __construct(
        private readonly Process $process,
        private readonly ProcessTelemetry $telemetry,
        private readonly string $laravelLogPath,
        private readonly int $baselineLaravelLogBytes,
    ) {}

    /**
     * @param  list<string>  $artisanArgs
     * @param  array<string, string>  $envOverrides
     */
    public static function start(
        array $artisanArgs,
        array $envOverrides = [],
        bool $opcacheCli = true,
        string $jit = 'disable',
        ?string $workingDirectory = null,
    ): self {
        $workDir = $workingDirectory ?? base_path();

        return self::startScript(
            "$workDir/artisan",
            $artisanArgs,
            $envOverrides,
            $opcacheCli,
            $jit,
            $workDir,
        );
    }

    /**
     * @param  list<string>  $args
     * @param  array<string, string>  $envOverrides
     */
    public static function startScript(
        string $scriptPath,
        array $args = [],
        array $envOverrides = [],
        bool $opcacheCli = true,
        string $jit = 'disable',
        ?string $workingDirectory = null,
    ): self {
        $workDir = $workingDirectory ?? base_path();
        $command = [
            PHP_BINARY,
            ...EnvironmentInspector::phpCliFlags($opcacheCli, $jit),
            $scriptPath,
            ...$args,
        ];

        $environment = EnvironmentInspector::environmentOverrides(
            redisClient: $envOverrides['REDIS_CLIENT'] ?? 'phpredis',
            cacheStore: $envOverrides['CACHE_STORE'] ?? 'redis',
            extra: $envOverrides,
        );

        $laravelLogPath = "$workDir/storage/logs/laravel.log";
        $baselineLogBytes = self::fileSizeBytes($laravelLogPath);

        $process = new Process(
            $command,
            $workDir,
            $environment,
            timeout: null,
        );

        $instance = new self(
            $process,
            new ProcessTelemetry,
            $laravelLogPath,
            $baselineLogBytes,
        );

        $process->start(function (string $type, string $chunk) use ($instance): void {
            if ($type === Process::ERR) {
                $instance->stderr = substr($instance->stderr.$chunk, -self::MAX_BUFFER_BYTES);

                return;
            }

            $instance->stdout = substr($instance->stdout.$chunk, -self::MAX_BUFFER_BYTES);
        });

        return $instance;
    }

    public function pid(): int
    {
        $this->ensureRunning();

        return $this->process->getPid()
            ?? throw new RuntimeException('The benchmark process has no process ID.');
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function ensureRunning(): void
    {
        if ($this->process->isRunning()) {
            return;
        }

        throw new RuntimeException(
            'The benchmark process stopped unexpectedly. '.$this->diagnosticOutput(),
        );
    }

    public function waitForQueueHandoff(
        BackendStore $backend,
        string $queue,
        int $minCount,
        float $timeoutSeconds,
    ): float {
        $startedAt = hrtime(true);
        $deadline = $startedAt + (int) round($timeoutSeconds * 1_000_000_000);

        do {
            $this->ensureRunning();

            if ($backend->queueLength($queue) >= $minCount) {
                return (hrtime(true) - $startedAt) / 1_000_000_000.0;
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException(
            "Timed out waiting for [$queue] to reach $minCount handoff(s). ".$this->diagnosticOutput(),
        );
    }

    public function waitForStdoutLine(string $needle, float $timeoutSeconds): float
    {
        $startedAt = hrtime(true);
        $deadline = $startedAt + (int) round($timeoutSeconds * 1_000_000_000);

        do {
            $running = $this->process->isRunning();

            if ($this->stdoutContainsLine($needle)) {
                return (hrtime(true) - $startedAt) / 1_000_000_000.0;
            }

            if (! $running) {
                throw new RuntimeException(
                    "The benchmark process exited before emitting [$needle]. ".$this->diagnosticOutput(),
                );
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException(
            "Timed out waiting for stdout line [$needle]. ".$this->diagnosticOutput(),
        );
    }

    public function snapshot(bool $capturePhysicalMemory = false): ProcessSnapshot
    {
        return $this->telemetry->snapshot($this->pid(), $capturePhysicalMemory);
    }

    public function stopGracefully(float $timeoutSeconds = 10.0): StopResult
    {
        $startedAt = hrtime(true);

        if (! $this->process->isRunning()) {
            $exitCode = $this->process->getExitCode();

            return new StopResult(
                cleanExit: $exitCode === 0,
                exitCode: $exitCode,
                elapsedSeconds: 0.0,
                orphansKilled: 0,
                stdout: $this->stdout,
                stderr: $this->stderr,
            );
        }

        $pids = $this->captureTreePids();
        $this->process->signal(SIGTERM);

        $deadline = $startedAt + (int) round(max(0.0, $timeoutSeconds) * 1_000_000_000);
        $exitedWithinTimeout = false;

        do {
            $parentRunning = $this->process->isRunning();

            if ($this->telemetry->runningPids($pids) === [] && ! $parentRunning) {
                $exitedWithinTimeout = true;

                break;
            }

            usleep(25_000);
        } while (hrtime(true) < $deadline);

        $orphansKilled = 0;

        if (! $exitedWithinTimeout) {
            $survivors = $this->telemetry->runningPids($pids);

            foreach ($survivors as $survivorPid) {
                if (posix_kill($survivorPid, SIGKILL)) {
                    $orphansKilled++;
                }
            }

            $this->process->stop(0, SIGKILL);

            $killDeadline = hrtime(true) + 2_000_000_000;
            while ($this->telemetry->runningPids($pids) !== [] && hrtime(true) < $killDeadline) {
                usleep(10_000);
            }
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000.0;
        $exitCode = $this->process->getExitCode();
        $terminatedBySigterm = $this->process->hasBeenSignaled()
            && $this->process->getTermSignal() === SIGTERM;

        $cleanExit = $exitedWithinTimeout
            && ($exitCode === 0 || $terminatedBySigterm);

        return new StopResult(
            cleanExit: $cleanExit,
            exitCode: $exitCode,
            elapsedSeconds: $elapsedSeconds,
            orphansKilled: $orphansKilled,
            stdout: $this->stdout,
            stderr: $this->stderr,
        );
    }

    public function forceKill(): void
    {
        if (! $this->process->isRunning()) {
            return;
        }

        $pids = $this->captureTreePids();

        foreach ($this->telemetry->runningPids($pids) as $pid) {
            posix_kill($pid, SIGKILL);
        }

        $this->process->stop(0, SIGKILL);
    }

    public function laravelLogDeltaBytes(): int
    {
        return max(0, self::fileSizeBytes($this->laravelLogPath) - $this->baselineLaravelLogBytes);
    }

    public function stdout(): string
    {
        return $this->stdout;
    }

    public function stderr(): string
    {
        return $this->stderr;
    }

    /**
     * @return list<int>
     */
    private function captureTreePids(): array
    {
        $rootPid = $this->process->getPid();

        if ($rootPid === null) {
            return [];
        }

        try {
            return $this->telemetry->snapshot($rootPid, false)->pids();
        } catch (Throwable) {
            return [$rootPid];
        }
    }

    private function stdoutContainsLine(string $needle): bool
    {
        foreach (preg_split('/\R/', $this->stdout) ?: [] as $line) {
            if (str_contains($line, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function diagnosticOutput(): string
    {
        return trim($this->stderr."\n".$this->stdout);
    }

    private static function fileSizeBytes(string $path): int
    {
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return 0;
        }

        $size = filesize($path);

        return is_int($size) ? $size : 0;
    }
}
