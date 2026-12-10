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
use Illuminate\Redis\RedisManager;
use RuntimeException;

class RuntimeSuite implements BenchmarkSuite
{
    private const int DEFAULT_SUBSCRIPTIONS = 14;

    private const int DEFAULT_MESSAGES_PER_SUBSCRIPTION = 100;

    private const int DEFAULT_SHUTDOWN_TRIGGER = 28;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly DatabaseManager $database,
        private readonly RedisManager $redis,
        private readonly EnvironmentInspector $environmentInspector,
    ) {}

    public function suite(): Suite
    {
        return Suite::Runtime;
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

        $subscriptions = $config->subscriptions[0] ?? self::DEFAULT_SUBSCRIPTIONS;
        $activeSubscriptions = max(1, min($config->activeSubscriptions, $subscriptions));
        $processes = $config->processes;
        $prefetch = $config->prefetchValues[0] ?? 10;
        $payloadBytes = $config->payloadBytes[0] ?? 100;
        $messagesPerSub = isset($options['messages_per_sub']) && is_int($options['messages_per_sub']) && $options['messages_per_sub'] > 0
            ? $options['messages_per_sub']
            : self::DEFAULT_MESSAGES_PER_SUBSCRIPTION;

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

        if ($config->handoffDelayUs > 0) {
            $notes[] = sprintf(
                'Synthetic handoff pacing enabled (--handoff-delay-us=%d): throughput reflects injected delay, not pure unpaced handoff speed.',
                $config->handoffDelayUs,
            );
        }

        for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
            $notify(sprintf(
                'Running %s runtime fairness & shutdown pass %d/%d (%d subs, %d active, %d processes).',
                $config->driver->label(),
                $runIndex,
                $config->runs,
                $subscriptions,
                $activeSubscriptions,
                $processes,
            ));

            [$runRecord, $gates] = $this->runIteration(
                $adapter,
                $backend,
                $config,
                $runIndex,
                $subscriptions,
                $activeSubscriptions,
                $processes,
                $prefetch,
                $payloadBytes,
                $messagesPerSub,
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

        $idleSubscriptions = max(0, $subscriptions - $activeSubscriptions);
        $workerPhrase = $processes === 1 ? '1 worker process' : "{$processes} worker processes";
        $subPhrase = $subscriptions === 1 ? '1 subscription' : "{$subscriptions} subscriptions";
        $pacingClause = $config->handoffDelayUs > 0
            ? sprintf(' (with %d µs synthetic handoff pacing)', $config->handoffDelayUs)
            : '';

        $scopeStatement = sprintf(
            'Local %s with %s (%d active, %d idle) across %s, measuring multi-subscription fairness and graceful shutdown%s.',
            $config->driver->label(),
            $subPhrase,
            $activeSubscriptions,
            $idleSubscriptions,
            $workerPhrase,
            $pacingClause,
        );

        return new RunArtifact(
            suite: Suite::Runtime,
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
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>}
     */
    private function runIteration(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        int $runIndex,
        int $subscriptions,
        int $activeSubscriptions,
        int $processes,
        int $prefetch,
        int $payloadBytes,
        int $messagesPerSub,
        Closure $notify,
    ): array {
        $gates = [];

        // 1. Active multi-lane fairness pass
        $notify("Run {$runIndex}: measuring active multi-lane consumption.");
        $activeRunId = SuiteSupport::runId(Suite::Runtime, $config->driver, $runIndex, 'act');
        $activeContext = $adapter->prepareIsolatedEnvironment($activeRunId, [
            'queue_type' => 'classic',
            'subscriptions' => $subscriptions,
            'active_subscriptions' => $activeSubscriptions,
            'capture_handoffs' => true,
            'prefetch' => $prefetch,
            'processes' => $processes,
            'handoff_delay_us' => $config->handoffDelayUs,
            'ensure_topology' => true,
        ]);

        try {
            $active = $this->measureActivePass(
                $adapter,
                $backend,
                $activeContext,
                $config,
                $runIndex,
                $subscriptions,
                $activeSubscriptions,
                $processes,
                $prefetch,
                $payloadBytes,
                $messagesPerSub,
            );
            array_push($gates, ...$active['gates']);
        } finally {
            $adapter->cleanupEnvironment($activeContext);
        }

        // 2. Graceful SIGTERM mid-backlog shutdown pass
        $notify("Run {$runIndex}: measuring graceful SIGTERM shutdown.");
        $shutdownRunId = SuiteSupport::runId(Suite::Runtime, $config->driver, $runIndex, 'sht');
        $shutdownContext = $adapter->prepareIsolatedEnvironment($shutdownRunId, [
            'queue_type' => 'classic',
            'subscriptions' => $subscriptions,
            'active_subscriptions' => $activeSubscriptions,
            'capture_handoffs' => true,
            'prefetch' => $prefetch,
            'processes' => $processes,
            'handoff_delay_us' => $config->handoffDelayUs,
            'ensure_topology' => true,
        ]);

        try {
            $shutdown = $this->measureShutdownPass(
                $adapter,
                $backend,
                $shutdownContext,
                $config,
                $runIndex,
                $subscriptions,
                $activeSubscriptions,
                $processes,
                $prefetch,
                $payloadBytes,
                $messagesPerSub,
            );
            array_push($gates, ...$shutdown['gates']);
        } finally {
            $adapter->cleanupEnvironment($shutdownContext);
        }

        $treeMemoryBytes = $active['tree_physical_bytes'] ?? $active['tree_rss_bytes'];

        $metrics = [
            'handoffs_per_second' => SuiteSupport::metric($active['throughput'], 'handoffs/s', true, 'throughput', primary: true),
            'lane_interval_p95_ms' => SuiteSupport::metric($active['p95_ms'], 'ms', false, 'latency', primary: true),
            'shutdown_seconds' => SuiteSupport::metric($shutdown['elapsed_seconds'], 's', false, 'latency', primary: true),
            'tree_memory_mib' => SuiteSupport::metric(SuiteSupport::bytesToMiB($treeMemoryBytes), 'MiB', false, 'memory', primary: true),
            'lane_interval_worst_ms' => SuiteSupport::metric($active['worst_ms'], 'ms', false, 'latency', primary: false),
        ];

        $runRecord = [
            'run' => $runIndex,
            'driver' => $config->driver->value,
            'metrics' => $metrics,
            'details' => [
                'subscriptions' => $subscriptions,
                'active_subscriptions' => $activeSubscriptions,
                'configured_processes' => $processes,
                'observed_processes' => $active['observed_processes'],
                'handoffs' => $active['handoffs'],
                'redeliveries' => $active['redeliveries'],
                'handoffs_before_shutdown' => $shutdown['before'],
                'handoffs_after_shutdown' => $shutdown['after'],
                'ready_after_shutdown' => $shutdown['ready'],
                'unacknowledged_after_shutdown' => $shutdown['unacknowledged'],
            ],
            'verification_passed' => (new VerificationReport($gates))->passed(),
            'emulator_bound' => false,
            'host_contended' => false,
        ];

        return [$runRecord, $gates];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{
     *     observed_processes: int,
     *     handoffs: int,
     *     throughput: float,
     *     p95_ms: float,
     *     worst_ms: float,
     *     redeliveries: int,
     *     tree_rss_bytes: int,
     *     tree_physical_bytes: int|null,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureActivePass(
        DriverAdapter $adapter,
        BackendStore $backend,
        array $context,
        RunConfig $config,
        int $runIndex,
        int $subscriptions,
        int $activeSubscriptions,
        int $processes,
        int $prefetch,
        int $payloadBytes,
        int $messagesPerSub,
    ): array {
        $backend->reset();
        $adapter->seedBacklog($context, Workload::TOPIC, $messagesPerSub, $payloadBytes);

        $env = $this->runtimeEnv($config, $context, $subscriptions, $activeSubscriptions, $processes, $prefetch);
        $expectedTotal = $activeSubscriptions * $messagesPerSub;

        $process = SpoolrailProcess::start(
            ['spoolrail', '--connection='.$config->driver->value, '--no-interaction'],
            $env,
            $config->opcacheCli,
            $config->jit,
            $this->app->basePath(),
        );

        try {
            $handoffs = $this->waitForCapturedHandoffs($process, $subscriptions, $expectedTotal, 90.0);
            // Capture OS RSS and physical footprint strictly after workload completion.
            $snapshot = $process->snapshot(capturePhysicalMemory: true);
            $logDelta = $process->laravelLogDeltaBytes();
        } finally {
            $stopResult = $process->stopGracefully(15.0);
        }

        $timestamps = [];
        $intervals = [];
        $redeliveries = 0;
        $laneDistributionOk = true;
        $laneMismatchDetail = '';

        foreach (array_values($handoffs) as $index => $subscriptionHandoffs) {
            $subscriptionNumber = $index + 1;
            $isActive = intdiv($subscriptionNumber * $activeSubscriptions, $subscriptions)
                > intdiv(($subscriptionNumber - 1) * $activeSubscriptions, $subscriptions);
            $expected = $isActive ? $messagesPerSub : 0;

            if (count($subscriptionHandoffs) !== $expected) {
                $laneDistributionOk = false;
                $laneMismatchDetail = sprintf(
                    'Subscription %d expected %d handoffs, observed %d.',
                    $subscriptionNumber,
                    $expected,
                    count($subscriptionHandoffs),
                );
            }

            if ($subscriptionHandoffs === []) {
                continue;
            }

            $laneTimestamps = array_column($subscriptionHandoffs, 'handed_off_at_nanoseconds');
            sort($laneTimestamps);
            array_push($timestamps, ...$laneTimestamps);

            for ($i = 1, $len = count($laneTimestamps); $i < $len; $i++) {
                $intervals[] = ($laneTimestamps[$i] - $laneTimestamps[$i - 1]) / 1_000_000.0;
            }

            $redeliveries += count(array_filter(
                $subscriptionHandoffs,
                static fn (array $handoff): bool => $handoff['redelivered'] === true,
            ));
        }

        sort($timestamps);
        sort($intervals);

        if ($timestamps === [] || $intervals === []) {
            throw new RuntimeException('Active runtime pass produced no measurable lane intervals.');
        }

        $durationSeconds = (max($timestamps) - min($timestamps)) / 1_000_000_000.0;
        if ($durationSeconds <= 0.0) {
            throw new RuntimeException('Active runtime pass produced zero measurable duration.');
        }

        $p95Index = max(0, (int) ceil(count($intervals) * 0.95) - 1);
        $expectedProcessCount = min($processes, $subscriptions) + 1;
        $gatePrefix = "run{$runIndex}.active";

        $gates = [
            $laneDistributionOk
                ? VerificationGate::pass("{$gatePrefix}.lane_work_count", "All {$subscriptions} lanes matched expected active/idle counts ({$expectedTotal} total).")
                : VerificationGate::fail("{$gatePrefix}.lane_work_count", $laneMismatchDetail),
            $snapshot->processCount() === $expectedProcessCount
                ? VerificationGate::pass("{$gatePrefix}.process_count", "Observed {$snapshot->processCount()} processes.")
                : VerificationGate::fail("{$gatePrefix}.process_count", "Expected {$expectedProcessCount} processes, observed {$snapshot->processCount()}."),
            $redeliveries === 0
                ? VerificationGate::pass("{$gatePrefix}.zero_redeliveries", '0 redeliveries observed.')
                : VerificationGate::fail("{$gatePrefix}.zero_redeliveries", "Observed {$redeliveries} redeliveries."),
            $logDelta === 0
                ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
            ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs.', $stopResult->elapsedSeconds))
                : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
        ];

        return [
            'observed_processes' => $snapshot->processCount(),
            'handoffs' => count($timestamps),
            'throughput' => (count($timestamps) - 1) / $durationSeconds,
            'p95_ms' => $intervals[$p95Index],
            'worst_ms' => max($intervals),
            'redeliveries' => $redeliveries,
            'tree_rss_bytes' => $snapshot->totalRssBytes(),
            'tree_physical_bytes' => $snapshot->totalPhysicalBytes(),
            'gates' => $gates,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{
     *     before: int,
     *     after: int,
     *     ready: int,
     *     unacknowledged: int,
     *     elapsed_seconds: float,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureShutdownPass(
        DriverAdapter $adapter,
        BackendStore $backend,
        array $context,
        RunConfig $config,
        int $runIndex,
        int $subscriptions,
        int $activeSubscriptions,
        int $processes,
        int $prefetch,
        int $payloadBytes,
        int $messagesPerSub,
    ): array {
        $backend->reset();
        $env = $this->runtimeEnv($config, $context, $subscriptions, $activeSubscriptions, $processes, $prefetch);

        // When unpaced, use enough backlog so SIGTERM arrives cleanly mid-backlog without draining first.
        $shutdownMessagesPerSub = $config->handoffDelayUs === 0
            ? max($messagesPerSub, 250)
            : $messagesPerSub;
        $totalPublished = $activeSubscriptions * $shutdownMessagesPerSub;
        $shutdownTrigger = max(1, min(self::DEFAULT_SHUTDOWN_TRIGGER, intdiv($totalPublished, 4)));

        $process = SpoolrailProcess::start(
            ['spoolrail', '--connection='.$config->driver->value, '--no-interaction'],
            $env,
            $config->opcacheCli,
            $config->jit,
            $this->app->basePath(),
        );

        try {
            $expectedProcessCount = min($processes, $subscriptions) + 1;
            $this->waitForWorkerTree($process, $expectedProcessCount, 30.0);
            // Allow worker subscriptions to finish binding before seeding the shutdown burst.
            usleep(500_000);

            $adapter->seedBacklog($context, Workload::TOPIC, $shutdownMessagesPerSub, $payloadBytes);
            $this->waitForCapturedHandoffs($process, $subscriptions, $shutdownTrigger, 60.0);
            $before = $this->totalCapturedHandoffCount($subscriptions);
            $logDelta = $process->laravelLogDeltaBytes();
        } finally {
            $stopResult = $process->stopGracefully(15.0);
        }

        $after = $this->totalCapturedHandoffCount($subscriptions);
        $totals = $this->inspectAllSubscriptionQueues($adapter, $context, $subscriptions, $totalPublished - $after, ! $config->driver->isEmulator());
        $gatePrefix = "run{$runIndex}.shutdown";

        $nonDrained = $after < $totalPublished;
        $conserved = ($totals['ready'] + $after) === $totalPublished;

        $gates = [
            $nonDrained
                ? VerificationGate::pass("{$gatePrefix}.non_drained", "Stopped mid-backlog ({$after}/{$totalPublished} handed off).")
                : VerificationGate::fail("{$gatePrefix}.non_drained", "Workload drained completely before exit ({$after}/{$totalPublished})."),
            $config->driver->isEmulator()
                ? VerificationGate::pass("{$gatePrefix}.conservation", "Emulator queue depth inspection best-effort (ready={$totals['ready']}, handoffs={$after}).", fatal: false)
                : ($conserved
                    ? VerificationGate::pass("{$gatePrefix}.conservation", "ready ({$totals['ready']}) + handoffs ({$after}) == published ({$totalPublished}).")
                    : VerificationGate::fail("{$gatePrefix}.conservation", "ready ({$totals['ready']}) + handoffs ({$after}) != published ({$totalPublished}).")),
            $totals['unacknowledged'] === 0
                ? VerificationGate::pass("{$gatePrefix}.zero_unacknowledged", '0 unacknowledged messages after graceful shutdown.')
                : VerificationGate::fail("{$gatePrefix}.zero_unacknowledged", "{$totals['unacknowledged']} unacknowledged messages remained after shutdown."),
            ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                ? VerificationGate::pass("{$gatePrefix}.clean_exit", sprintf('Clean exit in %.2fs, 0 orphans.', $stopResult->elapsedSeconds))
                : VerificationGate::fail("{$gatePrefix}.clean_exit", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
            $logDelta === 0
                ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
        ];

        return [
            'before' => $before,
            'after' => $after,
            'ready' => $totals['ready'],
            'unacknowledged' => $totals['unacknowledged'],
            'elapsed_seconds' => $stopResult->elapsedSeconds,
            'gates' => $gates,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, string>
     */
    private function runtimeEnv(
        RunConfig $config,
        array $context,
        int $subscriptions,
        int $activeSubscriptions,
        int $processes,
        int $prefetch,
    ): array {
        $extra = [
            'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => (string) $subscriptions,
            'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => (string) $activeSubscriptions,
            'SPOOLRAIL_CONSUMER_PROCESSES' => (string) $processes,
            'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
            'BENCHMARK_CAPTURE_HANDOFFS' => 'true',
            'SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS' => 'true',
        ];

        // Only set synthetic pacing when explicitly requested (> 0).
        if ($config->handoffDelayUs > 0) {
            $extra['BENCHMARK_HANDOFF_DELAY_US'] = (string) $config->handoffDelayUs;
            $extra['SPOOLRAIL_BENCHMARK_HANDOFF_DELAY_MICROSECONDS'] = (string) $config->handoffDelayUs;
        }

        return SuiteSupport::subprocessEnv($config, $context, $extra);
    }

    private function waitForWorkerTree(SpoolrailProcess $process, int $expectedProcesses, float $timeoutSeconds): void
    {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        do {
            if (! $process->isRunning()) {
                throw new RuntimeException('Consumer process exited while waiting for worker tree startup.');
            }

            try {
                if ($process->snapshot(capturePhysicalMemory: false)->processCount() >= $expectedProcesses) {
                    return;
                }
            } catch (RuntimeException) {
                // Process table may still be populating right after spawn.
            }

            usleep(50_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException("Timed out waiting for {$expectedProcesses} consumer processes.");
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{ready: int, unacknowledged: int}
     */
    private function inspectAllSubscriptionQueues(
        DriverAdapter $adapter,
        array $context,
        int $subscriptions,
        int $expectedReady,
        bool $waitForSettlement,
    ): array {
        $deadline = hrtime(true) + ($waitForSettlement ? 15 : 1) * 1_000_000_000;
        $ready = 0;
        $unacknowledged = 0;

        do {
            $ready = 0;
            $unacknowledged = 0;

            for ($index = 1; $index <= $subscriptions; $index++) {
                $state = $adapter->inspectQueueState($context, Workload::subscription($index));
                $ready += $state->ready;
                $unacknowledged += $state->unacknowledged;
            }

            if (! $waitForSettlement || ($ready === $expectedReady && $unacknowledged === 0)) {
                return ['ready' => $ready, 'unacknowledged' => $unacknowledged];
            }

            usleep(200_000);
        } while (hrtime(true) < $deadline);

        return ['ready' => $ready, 'unacknowledged' => $unacknowledged];
    }

    /**
     * @return array<string, list<array{handed_off_at_nanoseconds: int, redelivered: bool|null}>>
     */
    private function waitForCapturedHandoffs(
        SpoolrailProcess $process,
        int $subscriptions,
        int $expectedTotal,
        float $timeoutSeconds,
    ): array {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        do {
            if (! $process->isRunning()) {
                throw new RuntimeException('Consumer exited unexpectedly while waiting for captured handoffs.');
            }

            if ($this->totalCapturedHandoffCount($subscriptions) >= $expectedTotal) {
                return $this->readCapturedHandoffs($subscriptions);
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException("Timed out waiting for {$expectedTotal} captured benchmark handoffs.");
    }

    private function totalCapturedHandoffCount(int $subscriptions): int
    {
        $total = 0;
        $connection = $this->redis->connection('default');

        for ($index = 1; $index <= $subscriptions; $index++) {
            $subscription = Workload::subscription($index);
            $total += (int) $connection->llen("queues:{$subscription}");
        }

        return $total;
    }

    /**
     * @return array<string, list<array{handed_off_at_nanoseconds: int, redelivered: bool|null}>>
     */
    private function readCapturedHandoffs(int $subscriptions): array
    {
        $handoffs = [];
        $connection = $this->redis->connection('default');

        for ($index = 1; $index <= $subscriptions; $index++) {
            $subscription = Workload::subscription($index);
            $items = $connection->lrange("queues:{$subscription}", 0, -1);

            if (! is_array($items)) {
                throw new RuntimeException("Redis returned an invalid handoff list for [{$subscription}].");
            }

            $handoffs[$subscription] = array_values(array_map(
                fn (mixed $item): array => $this->parseHandoffItem($subscription, $item),
                $items,
            ));
        }

        return $handoffs;
    }

    /**
     * @return array{handed_off_at_nanoseconds: int, redelivered: bool|null}
     */
    private function parseHandoffItem(string $subscription, mixed $item): array
    {
        if (! is_string($item)) {
            throw new RuntimeException("Redis returned a non-string handoff payload for [{$subscription}].");
        }

        $payload = json_decode($item, true);
        $observation = is_array($payload) ? ($payload['spoolrail_benchmark'] ?? null) : null;
        $recordedSubscription = is_array($observation) ? ($observation['subscription'] ?? null) : null;
        $handedOffAt = is_array($observation) ? ($observation['handed_off_at_nanoseconds'] ?? null) : null;
        $redelivered = is_array($observation) ? ($observation['redelivered'] ?? null) : null;

        if ($recordedSubscription !== $subscription
            || ! is_int($handedOffAt)
            || (! is_bool($redelivered) && $redelivered !== null)
        ) {
            throw new RuntimeException("Redis returned an incomplete handoff observation for [{$subscription}].");
        }

        return [
            'handed_off_at_nanoseconds' => $handedOffAt,
            'redelivered' => $redelivered,
        ];
    }
}
