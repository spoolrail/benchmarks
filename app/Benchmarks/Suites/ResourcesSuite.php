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
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;

class ResourcesSuite implements BenchmarkSuite
{
    private const int SETTLE_SECONDS = 2;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly DatabaseManager $database,
        private readonly EnvironmentInspector $environmentInspector,
    ) {}

    public function suite(): Suite
    {
        return Suite::Resources;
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

        $subscriptionCounts = $config->subscriptions !== [] ? $config->subscriptions : [1, 5, 10, 25];
        $processes = $config->processes;
        $prefetch = $config->prefetchValues[0] ?? 10;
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

        for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
            $notify(sprintf(
                'Running %s consumer resource pass %d/%d across [%s] subscriptions.',
                $config->driver->label(),
                $runIndex,
                $config->runs,
                implode(', ', array_map('strval', $subscriptionCounts)),
            ));

            [$runRecord, $gates] = $this->runIteration(
                $adapter,
                $backend,
                $config,
                $queueName,
                $runIndex,
                $subscriptionCounts,
                $processes,
                $prefetch,
                $payloadBytes,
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

        $subPhrase = count($subscriptionCounts) === 1
            ? ($subscriptionCounts[0] === 1 ? '1 subscription' : "{$subscriptionCounts[0]} subscriptions")
            : SuiteSupport::joinNaturalList(array_map('strval', $subscriptionCounts)).' subscriptions';
        $workerPhrase = $processes === 1 ? '1 worker process' : "{$processes} worker processes";

        $scopeStatement = sprintf(
            'Local %s measuring warm startup time and idle memory and CPU across %s (%s).',
            $config->driver->label(),
            $subPhrase,
            $workerPhrase,
        );

        return new RunArtifact(
            suite: Suite::Resources,
            driver: $config->driver,
            label: $config->label,
            quick: $config->quick,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            environment: $environment,
            config: $config,
            runs: $runs,
            summary: SuiteSupport::aggregateRunMetrics($runs),
            verification: new VerificationReport($allGates),
            limiterProfile: null,
            scopeStatement: $scopeStatement,
            notes: $notes,
        );
    }

    /**
     * @param  list<int>  $subscriptionCounts
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>}
     */
    private function runIteration(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        string $queueName,
        int $runIndex,
        array $subscriptionCounts,
        int $processes,
        int $prefetch,
        int $payloadBytes,
        Closure $notify,
    ): array {
        $metrics = [];
        $gates = [];
        $details = [];

        foreach ($subscriptionCounts as $subscriptions) {
            $notify("Run {$runIndex}: measuring {$subscriptions} subscription(s) startup + {$config->soakSeconds}s idle soak.");
            $runId = SuiteSupport::runId(Suite::Resources, $config->driver, $runIndex, "s{$subscriptions}");

            $context = $adapter->prepareIsolatedEnvironment($runId, [
                'queue_type' => 'classic',
                'subscriptions' => $subscriptions,
                'active_subscriptions' => $subscriptions,
                'capture_handoffs' => false,
                'prefetch' => $prefetch,
                'processes' => $processes,
                'ensure_topology' => true,
            ]);

            try {
                $backend->reset();
                $env = SuiteSupport::subprocessEnv($config, $context, [
                    'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => (string) $subscriptions,
                    'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => (string) $subscriptions,
                    'SPOOLRAIL_CONSUMER_PROCESSES' => (string) $processes,
                    'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
                ]);

                $expectedProcessCount = min($processes, $subscriptions) + 1;
                $startedAt = hrtime(true);

                $process = SpoolrailProcess::start(
                    ['spoolrail', '--connection='.$config->driver->value, '--no-interaction'],
                    $env,
                    $config->opcacheCli,
                    $config->jit,
                    $this->app->basePath(),
                );

                $sameProcesses = true;

                try {
                    // Seed a single fanout probe and wait until all subscriptions hand off.
                    $adapter->seedBacklog($context, Workload::TOPIC, 1, $payloadBytes);
                    $process->waitForQueueHandoff($backend, $queueName, $subscriptions, 45.0);
                    $readyAt = hrtime(true);

                    $process->ensureRunning();
                    $startupWallSeconds = ($readyAt - $startedAt) / 1_000_000_000.0;

                    sleep(self::SETTLE_SECONDS);
                    $readySnapshot = $process->snapshot(capturePhysicalMemory: true);

                    for ($second = 0; $second < $config->soakSeconds; $second++) {
                        sleep(1);
                        $process->ensureRunning();
                    }

                    $afterIdleSnapshot = $process->snapshot(capturePhysicalMemory: true);
                    $sameProcesses = $readySnapshot->hasSameProcesses($afterIdleSnapshot);
                    $logDelta = $process->laravelLogDeltaBytes();
                } finally {
                    $stopResult = $process->stopGracefully(15.0);
                }

                $idleDuration = max(
                    0.001,
                    ($afterIdleSnapshot->capturedAtNanoseconds - $readySnapshot->capturedAtNanoseconds) / 1_000_000_000.0,
                );
                $treeCpuPercent = max(0.0, $afterIdleSnapshot->totalCpuSeconds() - $readySnapshot->totalCpuSeconds()) / $idleDuration * 100.0;
                $rootCpuPercent = max(0.0, $afterIdleSnapshot->root()->cpuSeconds - $readySnapshot->root()->cpuSeconds) / $idleDuration * 100.0;
                $workersCpuPercent = max(0.0, $afterIdleSnapshot->workerCpuSeconds() - $readySnapshot->workerCpuSeconds()) / $idleDuration * 100.0;

                $readyPhysical = $readySnapshot->totalPhysicalBytes();
                $idleMemoryBytes = $readyPhysical ?? $readySnapshot->totalRssBytes();

                $prefix = "subs_{$subscriptions}";
                $metrics["{$prefix}.startup_seconds"] = SuiteSupport::metric($startupWallSeconds, 's', false, 'latency', primary: true);
                $metrics["{$prefix}.idle_memory_mib"] = SuiteSupport::metric(SuiteSupport::bytesToMiB($idleMemoryBytes), 'MiB', false, 'memory', primary: true);
                $metrics["{$prefix}.idle_cpu_percent"] = SuiteSupport::metric($treeCpuPercent, '%', false, 'cpu_time', primary: true);

                $gatePrefix = "run{$runIndex}.{$prefix}";
                $gates[] = $readySnapshot->processCount() === $expectedProcessCount
                    ? VerificationGate::pass("{$gatePrefix}.process_count", "Observed {$readySnapshot->processCount()} processes.")
                    : VerificationGate::fail("{$gatePrefix}.process_count", "Expected {$expectedProcessCount} processes, observed {$readySnapshot->processCount()}.");
                $gates[] = $sameProcesses
                    ? VerificationGate::pass("{$gatePrefix}.soak_process_stability", 'Process tree PIDs remained unchanged across idle soak.')
                    : VerificationGate::fail("{$gatePrefix}.soak_process_stability", 'One or more consumer processes restarted during idle soak.');
                $gates[] = $logDelta === 0
                    ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                    : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes.");
                $gates[] = ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                    ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs.', $stopResult->elapsedSeconds))
                    : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled));

                $details[$prefix] = [
                    'subscriptions' => $subscriptions,
                    'observed_processes' => $readySnapshot->processCount(),
                    'idle_duration_s' => round($idleDuration, 3),
                    'idle_root_cpu_pct' => round($rootCpuPercent, 3),
                    'idle_workers_cpu_pct' => round($workersCpuPercent, 3),
                ];
            } finally {
                $adapter->cleanupEnvironment($context);
            }
        }

        $runRecord = [
            'run' => $runIndex,
            'driver' => $config->driver->value,
            'metrics' => $metrics,
            'details' => $details,
            'verification_passed' => (new VerificationReport($gates))->passed(),
            'emulator_bound' => false,
            'host_contended' => false,
        ];

        return [$runRecord, $gates];
    }
}
