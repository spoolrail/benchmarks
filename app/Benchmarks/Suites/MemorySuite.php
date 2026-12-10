<?php

declare(strict_types=1);

namespace App\Benchmarks\Suites;

use App\Benchmarks\Backends\BackendStore;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Drivers\DriverAdapter;
use App\Benchmarks\Drivers\SpoolrailProcess;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Environment\ProcessSample;
use App\Benchmarks\Environment\ProcessSnapshot;
use App\Benchmarks\Environment\ProcessTelemetry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use RuntimeException;
use Symfony\Component\Process\Process;

class MemorySuite implements BenchmarkSuite
{
    private const int SETTLE_SECONDS = 2;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly DatabaseManager $database,
        private readonly ProcessTelemetry $processTelemetry,
        private readonly EnvironmentInspector $environmentInspector,
    ) {}

    public function suite(): Suite
    {
        return Suite::Memory;
    }

    /**
     * @param  Closure(string): void|null  $progress
     * @param  array<string, mixed>  $options
     */
    public function run(RunConfig $config, ?Closure $progress = null, array $options = []): RunArtifact
    {
        $notify = $progress ?? static function (string $_message): void {};
        $adapter = SuiteSupport::makeAdapter($this->app, $config->driver);
        $backend = SuiteSupport::makeBackend($this->app, $this->config, $this->database, $config->cacheStore, $config->redisClient);
        $queueName = $this->config->string('queue.connections.redis.queue', 'default');
        $payloadBytes = $config->payloadBytes[0] ?? 100;

        $notify(sprintf('Checking %s availability.', $config->driver->label()));
        $adapter->verifyAvailable();

        $startedAt = CarbonImmutable::now('UTC')->toIso8601String();
        $cpuCores = $this->environmentInspector->cpuCores();
        $preLoad = $this->environmentInspector->loadAverage();

        $runs = [];
        $allGates = [];
        $notes = [];

        if ($config->quick) {
            $notes[] = 'Quick mode (--quick): single-run ballpark only, not valid for A/B verdicts.';
        }

        $physicalMetric = $this->processTelemetry->physicalMemoryMetric();
        if ($physicalMetric !== null) {
            $notes[] = "OS physical memory metric: {$physicalMetric}.";
        }

        for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
            $notify(sprintf('Running %s 7-stage memory attribution pass %d/%d.', $config->driver->label(), $runIndex, $config->runs));

            [$runRecord, $gates] = $this->runIteration(
                $adapter,
                $backend,
                $config,
                $queueName,
                $payloadBytes,
                $runIndex,
                $notify,
            );

            $runs[] = $runRecord;
            array_push($allGates, ...$gates);
        }

        $postLoad = $this->environmentInspector->loadAverage();
        $hostCheck = SuiteSupport::evaluateHostCleanliness($cpuCores, $preLoad, $postLoad);
        $allGates[] = $hostCheck['gate'];

        if ($hostCheck['contended']) {
            foreach ($runs as $idx => $run) {
                $runs[$idx]['host_contended'] = true;
            }
        }

        $finishedAt = CarbonImmutable::now('UTC')->toIso8601String();
        $environment = SuiteSupport::captureEnvironment(
            $this->environmentInspector,
            $config,
            $adapter->containerNames(),
            $preLoad,
            $postLoad,
            $this->app->basePath(),
        );

        $summary = SuiteSupport::aggregateRunMetrics($runs);

        $scopeStatement = sprintf(
            'Process memory breakdown from bare PHP to an active %s worker after handling its first message.',
            $config->driver->label(),
        );

        return new RunArtifact(
            suite: Suite::Memory,
            driver: $config->driver,
            label: $config->label,
            quick: $config->quick,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            environment: $environment,
            config: $config,
            runs: $runs,
            summary: $summary,
            verification: new VerificationReport($allGates),
            limiterProfile: null,
            scopeStatement: $scopeStatement,
            notes: $notes,
        );
    }

    /**
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>}
     */
    private function runIteration(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        string $queueName,
        int $payloadBytes,
        int $runIndex,
        Closure $notify,
    ): array {
        $phpFlags = EnvironmentInspector::phpCliFlags($config->opcacheCli, $config->jit);
        $baseEnv = EnvironmentInspector::environmentOverrides(
            redisClient: $config->redisClient,
            cacheStore: $config->cacheStore,
            extra: [
                'SPOOLRAIL_CONNECTION' => $config->driver->value,
                'SPOOLRAIL_HANDOFF_IDEMPOTENCY_CACHE_STORE' => $config->cacheStore,
            ],
        );

        $notify("Run {$runIndex}: stage 1/7 bare PHP.");
        $bare = $this->measureStandaloneStage(
            [PHP_BINARY, ...$phpFlags, '-r', 'fwrite(STDOUT, "ready\n"); sleep(300);'],
            $baseEnv,
        );

        $notify("Run {$runIndex}: stage 2/7 Laravel bootstrap.");
        $laravel = $this->measureStandaloneStage(
            [PHP_BINARY, ...$phpFlags, '-r', $this->laravelBootstrapCode().'fwrite(STDOUT, "ready\n"); sleep(300);'],
            $baseEnv,
        );

        $notify("Run {$runIndex}: stage 3/7 idle Artisan command.");
        $artisan = $this->measureStandaloneStage(
            [
                PHP_BINARY,
                ...$phpFlags,
                $this->app->basePath('artisan'),
                'benchmark:memory-probe',
                '--driver='.$config->driver->value,
                '--no-interaction',
            ],
            $baseEnv,
        );

        $notify("Run {$runIndex}: stage 4/7 resolved consumer dependencies ({$config->driver->label()}).");
        $resolvedDeps = $this->measureStandaloneStage(
            [
                PHP_BINARY,
                ...$phpFlags,
                $this->app->basePath('artisan'),
                'benchmark:memory-probe',
                '--driver='.$config->driver->value,
                '--consumer',
                '--no-interaction',
            ],
            $baseEnv,
        );

        $notify("Run {$runIndex}: stages 5-7/7 orchestrator, connected worker, and worker after first handoff.");
        $runId = SuiteSupport::runId(Suite::Memory, $config->driver, $runIndex);
        $context = $adapter->prepareIsolatedEnvironment($runId, [
            'queue_type' => 'classic',
            'subscriptions' => 1,
            'active_subscriptions' => 1,
            'capture_handoffs' => false,
            'prefetch' => $config->prefetchValues[0] ?? 10,
            'processes' => 1,
            'ensure_topology' => true,
        ]);

        try {
            $backend->reset();
            $consumerEnv = SuiteSupport::subprocessEnv($config, $context, [
                'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => '1',
                'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => '1',
                'SPOOLRAIL_CONSUMER_PROCESSES' => '1',
            ]);

            $process = SpoolrailProcess::start(
                ['spoolrail', '--connection='.$config->driver->value, '--no-interaction'],
                $consumerEnv,
                $config->opcacheCli,
                $config->jit,
                $this->app->basePath(),
            );

            $sameProcesses = true;

            try {
                $this->waitForWorkerProcess($process, 30.0);
                sleep(self::SETTLE_SECONDS);
                $connectedSnapshot = $this->requireTwoProcessSnapshot($process);
                $orchestrator = $connectedSnapshot->root();
                $connectedWorker = $connectedSnapshot->workers()[0];

                $adapter->seedBacklog($context, Workload::TOPIC, 1, $payloadBytes);
                $process->waitForQueueHandoff($backend, $queueName, 1, 30.0);
                sleep(self::SETTLE_SECONDS);

                $handedOffSnapshot = $this->requireTwoProcessSnapshot($process);
                $sameProcesses = $connectedSnapshot->hasSameProcesses($handedOffSnapshot);
                $handedOffWorker = $handedOffSnapshot->workers()[0];
                $logDelta = $process->laravelLogDeltaBytes();
            } finally {
                $stopResult = $process->stopGracefully(15.0);
            }
        } finally {
            $adapter->cleanupEnvironment($context);
        }

        $workerBytes = $handedOffWorker->physicalBytes ?? $handedOffWorker->rssBytes;
        $resolvedDepsBytes = $resolvedDeps->physicalBytes ?? $resolvedDeps->rssBytes;
        $artisanBytes = $artisan->physicalBytes ?? $artisan->rssBytes;
        $spoolrailOverheadBytes = $resolvedDepsBytes - $artisanBytes;

        $metrics = [
            'worker_memory_mib' => SuiteSupport::metric(SuiteSupport::bytesToMiB($workerBytes), 'MiB', false, 'memory', primary: true),
            'spoolrail_overhead_mib' => SuiteSupport::metric(SuiteSupport::bytesToMiB($spoolrailOverheadBytes), 'MiB', false, 'memory', primary: true),
        ];

        $stages = [
            'bare_php' => $bare,
            'laravel_bootstrap' => $laravel,
            'idle_artisan' => $artisan,
            'resolved_consumer_deps' => $resolvedDeps,
            'spoolrail_orchestrator' => $orchestrator,
            'connected_worker' => $connectedWorker,
            'worker_after_first_handoff' => $handedOffWorker,
        ];

        $stageDetails = [];

        foreach ($stages as $stageName => $sample) {
            $memoryBytes = $sample->physicalBytes ?? $sample->rssBytes;
            $metrics["stage.{$stageName}_mib"] = SuiteSupport::metric(
                SuiteSupport::bytesToMiB($memoryBytes),
                'MiB',
                false,
                'memory',
                primary: false,
            );

            $stageDetails[$stageName] = [
                'rss_bytes' => $sample->rssBytes,
                'physical_bytes' => $sample->physicalBytes,
            ];
        }

        $gatePrefix = "run{$runIndex}";
        $gates = [
            $sameProcesses
                ? VerificationGate::pass("{$gatePrefix}.worker_stability", 'Worker PID unchanged across first handoff.')
                : VerificationGate::fail("{$gatePrefix}.worker_stability", 'Worker process changed between connect and first handoff.'),
            $logDelta === 0
                ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
            ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs.', $stopResult->elapsedSeconds))
                : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
        ];

        $runRecord = [
            'run' => $runIndex,
            'driver' => $config->driver->value,
            'metrics' => $metrics,
            'stages' => $stageDetails,
            'verification_passed' => (new VerificationReport($gates))->passed(),
            'emulator_bound' => false,
            'host_contended' => false,
        ];

        return [$runRecord, $gates];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function measureStandaloneStage(array $command, array $env): ProcessSample
    {
        $process = new Process(
            $command,
            $this->app->basePath(),
            $env,
            timeout: null,
        );
        $process->start();

        try {
            $this->waitForProbeReady($process);
            sleep(self::SETTLE_SECONDS);
            $pid = $process->getPid() ?? throw new RuntimeException('Memory probe has no process ID.');
            $snapshot = $this->processTelemetry->snapshotWithPhysicalMemory($pid);

            if ($snapshot->processCount() !== 1) {
                throw new RuntimeException('Standalone memory probe created unexpected child processes.');
            }

            return $snapshot->root();
        } finally {
            $process->stop(1, SIGTERM);
        }
    }

    private function waitForProbeReady(Process $process): void
    {
        $deadline = hrtime(true) + 30 * 1_000_000_000;

        do {
            if (str_contains($process->getOutput(), "ready\n")) {
                return;
            }

            if (! $process->isRunning()) {
                throw new RuntimeException(
                    'Memory probe stopped unexpectedly. '.$process->getErrorOutput().$process->getOutput(),
                );
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Timed out waiting for memory probe readiness.');
    }

    private function waitForWorkerProcess(SpoolrailProcess $process, float $timeoutSeconds): void
    {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        do {
            if (! $process->isRunning()) {
                throw new RuntimeException('Consumer exited while waiting for worker process.');
            }

            try {
                if ($process->snapshot(capturePhysicalMemory: false)->processCount() >= 2) {
                    return;
                }
            } catch (RuntimeException) {
                // Retry until child process is visible in ps.
            }

            usleep(50_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Timed out waiting for supervised consumer worker process.');
    }

    private function requireTwoProcessSnapshot(SpoolrailProcess $process): ProcessSnapshot
    {
        if (! $process->isRunning()) {
            throw new RuntimeException('Consumer process exited before memory snapshot.');
        }

        $snapshot = $process->snapshot(capturePhysicalMemory: true);

        if ($snapshot->processCount() !== 2) {
            throw new RuntimeException(
                "Expected 2 consumer processes (orchestrator + worker), observed {$snapshot->processCount()}.",
            );
        }

        return $snapshot;
    }

    private function laravelBootstrapCode(): string
    {
        $autoload = var_export($this->app->basePath('vendor/autoload.php'), true);
        $bootstrap = var_export($this->app->basePath('bootstrap/app.php'), true);

        return "require {$autoload}; \$app = require {$bootstrap}; \$app->make("
            .'\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ';
    }
}
