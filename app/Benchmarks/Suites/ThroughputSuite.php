<?php

declare(strict_types=1);

namespace App\Benchmarks\Suites;

use App\Benchmarks\Backends\BackendStore;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Drivers\DriverAdapter;
use App\Benchmarks\Drivers\HttpCountingProxy;
use App\Benchmarks\Drivers\SpoolrailProcess;
use App\Benchmarks\Environment\ContainerTelemetry;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Environment\ProcessTelemetry;
use App\Benchmarks\Stats\SampleStats;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;

class ThroughputSuite implements BenchmarkSuite
{
    private const int LATENCY_WARMUP_MESSAGES = 10;

    private const int LATENCY_SAMPLES = 100;

    private const int PUBLISH_THROUGHPUT_WARMUP = 10;

    private const int CALIBRATION_SECONDS = 3;

    private const float CONSUMPTION_BACKLOG_HEADROOM = 2.0;

    private const int MAX_CONSUMPTION_ATTEMPTS = 2;

    private const int EMULATOR_PUBLISH_SAMPLES = 200;

    private const int EMULATOR_CONSUME_BACKLOG = 1_000;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly DatabaseManager $database,
        private readonly ProcessTelemetry $processTelemetry,
        private readonly ContainerTelemetry $containerTelemetry,
        private readonly EnvironmentInspector $environmentInspector,
    ) {}

    public function suite(): Suite
    {
        return Suite::Throughput;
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

        if ($config->driver->isEmulator()) {
            $emulatorMessages = isset($options['emulator_messages']) && is_int($options['emulator_messages']) && $options['emulator_messages'] > 0
                ? $options['emulator_messages']
                : self::EMULATOR_PUBLISH_SAMPLES;

            $emulatorBoundObserved = false;

            for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
                $notify(sprintf('Running %s client-overhead pass %d/%d.', $config->driver->label(), $runIndex, $config->runs));
                [$runRecord, $gates] = $this->runEmulatorIteration(
                    $adapter,
                    $backend,
                    $config,
                    $queueName,
                    $runIndex,
                    $emulatorMessages,
                    $notify,
                );
                if (($runRecord['emulator_bound'] ?? false) === true) {
                    $emulatorBoundObserved = true;
                }
                $runs[] = $runRecord;
                array_push($allGates, ...$gates);
            }

            if ($emulatorBoundObserved) {
                $notes[] = 'Emulator container CPU exceeded PHP worker CPU during measurement (client CPU, HTTP call count, and memory metrics remain valid).';
            }

            $payloadDescription = SuiteSupport::describePayloadSizes($config->payloadBytes);
            $lockDescription = SuiteSupport::describeLockStore($config->cacheStore);

            $scopeStatement = match ($config->driver) {
                Driver::SnsSqs => sprintf(
                    'Local MiniStack emulator with %s and %s. Measures PHP and AWS SDK client overhead only (no cloud network latency, TLS, IAM, disk persistence, or throttling).',
                    $payloadDescription,
                    $lockDescription,
                ),
                Driver::PubSub => sprintf(
                    'Local Google Pub/Sub emulator with %s and %s. Measures PHP and Pub/Sub SDK client overhead only (no cloud network latency, TLS, auth, disk persistence, or quotas).',
                    $payloadDescription,
                    $lockDescription,
                ),
                default => sprintf(
                    'Local %s emulator with %s and %s. Measures client overhead only.',
                    $config->driver->label(),
                    $payloadDescription,
                    $lockDescription,
                ),
            };
        } else {
            $queueTypes = $this->resolveQueueTypes($options);
            /** @var array<string, int> $calibratedBacklogs */
            $calibratedBacklogs = [];

            for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
                $notify(sprintf('Running RabbitMQ throughput pass %d/%d.', $runIndex, $config->runs));
                [$runRecord, $gates] = $this->runRabbitMqIteration(
                    $adapter,
                    $backend,
                    $config,
                    $queueName,
                    $queueTypes,
                    $runIndex,
                    $calibratedBacklogs,
                    $notify,
                );
                $runs[] = $runRecord;
                array_push($allGates, ...$gates);
            }

            $queueDescription = count($queueTypes) === 1
                ? "{$queueTypes[0]} queue"
                : SuiteSupport::joinNaturalList($queueTypes).' queues';

            $scopeStatement = sprintf(
                'Local 3-node RabbitMQ (%s) with %s and %s.',
                $queueDescription,
                SuiteSupport::describePayloadSizes($config->payloadBytes),
                SuiteSupport::describeLockStore($config->cacheStore),
            );
        }

        $limiterProfile = null;
        if ($config->profile) {
            $notify('Running separate unmeasured limiter profiling pass.');
            $limiterProfile = $this->runLimiterProfilePass($adapter, $backend, $config, $queueName);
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

        return new RunArtifact(
            suite: Suite::Throughput,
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
            limiterProfile: $limiterProfile,
            scopeStatement: $scopeStatement,
            notes: $notes,
        );
    }

    /**
     * @param  list<string>  $queueTypes
     * @param  array<string, int>  $calibratedBacklogs
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>}
     */
    private function runRabbitMqIteration(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        string $queueName,
        array $queueTypes,
        int $runIndex,
        array &$calibratedBacklogs,
        Closure $notify,
    ): array {
        $metrics = [];
        $gates = [];
        $details = [];

        foreach ($queueTypes as $queueType) {
            foreach ($config->payloadBytes as $payloadBytes) {
                $payloadLabel = SuiteSupport::formatPayloadLabel($payloadBytes);
                $prefixKey = $payloadBytes === 100 ? $queueType : "{$queueType}.{$payloadLabel}";
                $runId = SuiteSupport::runId(Suite::Throughput, $config->driver, $runIndex, "{$queueType}{$payloadBytes}");

                $context = $adapter->prepareIsolatedEnvironment($runId, [
                    'queue_type' => $queueType,
                    'subscriptions' => 1,
                    'active_subscriptions' => 1,
                    'prefetch' => $config->prefetchValues[0] ?? 10,
                    'processes' => 1,
                    'ensure_topology' => true,
                ]);

                try {
                    // 1. Publish latency (warmup + 100 isolated publishes -> p50 primary, p95 secondary)
                    $notify("Run {$runIndex}: measuring {$queueType} ({$payloadLabel}) publish latency.");
                    $backend->reset();
                    $adapter->publishBatchOrSingle($context, Workload::TOPIC, self::LATENCY_WARMUP_MESSAGES, $payloadBytes);
                    $latencyResult = $adapter->publishBatchOrSingle($context, Workload::TOPIC, self::LATENCY_SAMPLES, $payloadBytes);

                    if ($latencyResult['latencies_ms'] !== []) {
                        $latStats = SampleStats::fromValues($latencyResult['latencies_ms']);
                        $metrics["{$prefixKey}.publish_latency_p50_ms"] = SuiteSupport::metric($latStats->median, 'ms', false, 'latency', primary: true);
                        $metrics["{$prefixKey}.publish_latency_p95_ms"] = SuiteSupport::metric($latStats->p95, 'ms', false, 'latency', primary: false);
                    }

                    // 2. Publish throughput (timed window -> msg/s)
                    $notify("Run {$runIndex}: measuring {$queueType} ({$payloadLabel}) publish throughput.");
                    $pubThroughput = $this->measureTimedPublishThroughput($adapter, $context, $payloadBytes, $config->durationSeconds);
                    $metrics["{$prefixKey}.publish_throughput_msg_s"] = SuiteSupport::metric($pubThroughput['msg_per_second'], 'msg/s', true, 'throughput', primary: true);

                    $gates[] = $pubThroughput['published'] > 0
                        ? VerificationGate::pass("run{$runIndex}.{$prefixKey}.publish_work_count", "Published {$pubThroughput['published']} messages.")
                        : VerificationGate::fail("run{$runIndex}.{$prefixKey}.publish_work_count", 'Published 0 messages during timed window.');

                    // 3. Consume-to-handoff throughput across prefetch matrix
                    $calibrationKey = "{$queueType}:{$payloadBytes}";
                    if (! isset($calibratedBacklogs[$calibrationKey])) {
                        $notify("Sizing {$queueType} ({$payloadLabel}) consumption backlog.");
                        $calibratedBacklogs[$calibrationKey] = $this->calibrateBacklog(
                            $adapter,
                            $backend,
                            $context,
                            $config,
                            $queueName,
                            $payloadBytes,
                            $config->prefetchValues !== [] ? max($config->prefetchValues) : 10,
                        );
                    }

                    $lastWorkerMemoryBytes = null;

                    foreach ($config->prefetchValues as $prefetch) {
                        $notify("Run {$runIndex}: measuring {$queueType} ({$payloadLabel}) consume prefetch={$prefetch}.");
                        $consume = $this->measureRabbitMqConsume(
                            $adapter,
                            $backend,
                            $context,
                            $config,
                            $queueName,
                            $payloadBytes,
                            $prefetch,
                            $calibratedBacklogs[$calibrationKey],
                            "run{$runIndex}.{$prefixKey}.p{$prefetch}",
                            $notify,
                        );

                        $calibratedBacklogs[$calibrationKey] = max($calibratedBacklogs[$calibrationKey], $consume['backlog_used']);
                        array_push($gates, ...$consume['gates']);

                        $metrics["{$prefixKey}.consume_p{$prefetch}_msg_s"] = SuiteSupport::metric($consume['msg_per_second'], 'msg/s', true, 'throughput', primary: true);
                        $lastWorkerMemoryBytes = $consume['worker_physical_bytes'] ?? $consume['worker_rss_bytes'];

                        $details["{$prefixKey}.p{$prefetch}"] = [
                            'seeded' => $consume['seeded'],
                            'consumed' => $consume['consumed'],
                            'elapsed_seconds' => $consume['elapsed_seconds'],
                            'remaining_ready' => $consume['remaining_ready'],
                        ];
                    }

                    if ($lastWorkerMemoryBytes !== null) {
                        $metrics["{$prefixKey}.worker_memory_mib"] = SuiteSupport::metric(
                            SuiteSupport::bytesToMiB($lastWorkerMemoryBytes),
                            'MiB',
                            false,
                            'memory',
                            primary: false,
                        );
                    }
                } finally {
                    $adapter->cleanupEnvironment($context);
                }
            }
        }

        // Reorder so consume throughput leads as primary metric in A/B comparisons.
        $orderedMetrics = $this->prioritizeMetrics($metrics, 'consume_');

        $runRecord = [
            'run' => $runIndex,
            'driver' => $config->driver->value,
            'metrics' => $orderedMetrics,
            'details' => $details,
            'verification_passed' => (new VerificationReport($gates))->passed(),
            'emulator_bound' => false,
            'host_contended' => false,
        ];

        return [$runRecord, $gates];
    }

    /**
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>}
     */
    private function runEmulatorIteration(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        string $queueName,
        int $runIndex,
        int $publishSamples,
        Closure $notify,
    ): array {
        $metrics = [];
        $gates = [];
        $details = [];
        $anyEmulatorBound = false;
        $containerNames = $adapter->containerNames();
        $primaryContainer = $containerNames[0] ?? $config->driver->dockerServiceName();

        foreach ($config->payloadBytes as $payloadBytes) {
            $payloadLabel = SuiteSupport::formatPayloadLabel($payloadBytes);
            $runId = SuiteSupport::runId(Suite::Throughput, $config->driver, $runIndex, "p{$payloadBytes}");

            $context = $adapter->prepareIsolatedEnvironment($runId, [
                'subscriptions' => 1,
                'active_subscriptions' => 1,
                'prefetch' => $config->prefetchValues[0] ?? 10,
                'processes' => 1,
                'ensure_topology' => true,
            ]);

            try {
                // 1. Publish client overhead (PHP CPU us/msg + HTTP RPC count per 1k)
                $notify("Run {$runIndex}: measuring {$config->driver->label()} ({$payloadLabel}) publish client overhead.");
                $backend->reset();
                $adapter->publishBatchOrSingle($context, Workload::TOPIC, self::LATENCY_WARMUP_MESSAGES, $payloadBytes);

                $effectivePublishCount = $payloadBytes > 32_768
                    ? min($publishSamples, 50)
                    : $publishSamples;

                $containerCpuBeforePub = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);
                $phpCpuBeforePub = $this->processTelemetry->currentProcessCpuMicroseconds();
                $pubResult = $adapter->publishBatchOrSingle($context, Workload::TOPIC, $effectivePublishCount, $payloadBytes);
                $phpCpuDeltaPubUs = max(0, $this->processTelemetry->currentProcessCpuMicroseconds() - $phpCpuBeforePub);
                $containerCpuAfterPub = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);

                $pubCount = $pubResult['published'];
                $pubCpuUsPerMsg = ProcessTelemetry::cpuMicrosecondsPerMessage((float) $phpCpuDeltaPubUs, $pubCount);
                $rpcsPer1k = $pubCount > 0 ? ($pubResult['rpc_count'] / $pubCount) * 1_000.0 : 0.0;

                if ($containerCpuBeforePub !== null && $containerCpuAfterPub !== null) {
                    $emulatorPubCpu = max(0.0, $containerCpuAfterPub - $containerCpuBeforePub);
                    $pubAssessment = ContainerTelemetry::assessEmulatorBound(
                        $primaryContainer,
                        $emulatorPubCpu,
                        $phpCpuDeltaPubUs / 1_000_000.0,
                    );

                    if ($pubAssessment['emulator_bound']) {
                        $anyEmulatorBound = true;
                    }
                }

                $gates[] = $pubCount > 0
                    ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.publish_work_count", "Published {$pubCount} messages ({$pubResult['rpc_count']} RPCs).")
                    : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.publish_work_count", 'Published 0 messages.');

                // 2. Consume-to-handoff client overhead (PHP CPU us/msg + RSS/physical footprint + emulator CPU check)
                $notify("Run {$runIndex}: measuring {$config->driver->label()} ({$payloadLabel}) consume client overhead.");
                $consumeRunId = SuiteSupport::runId(Suite::Throughput, $config->driver, $runIndex, "c{$payloadBytes}");
                $consumeContext = $adapter->prepareIsolatedEnvironment($consumeRunId, [
                    'subscriptions' => 1,
                    'active_subscriptions' => 1,
                    'prefetch' => $config->prefetchValues[0] ?? 10,
                    'processes' => 1,
                    'ensure_topology' => true,
                ]);

                try {
                    $backend->reset();
                    $targetConsume = $payloadBytes > 32_768
                        ? min(self::EMULATOR_CONSUME_BACKLOG, 100)
                        : self::EMULATOR_CONSUME_BACKLOG;

                    $seeded = $adapter->seedBacklog($consumeContext, Workload::TOPIC, $targetConsume, $payloadBytes);
                    [$upstreamHost, $upstreamPort] = $this->resolveEmulatorUpstream($config->driver, $consumeContext);
                    $proxy = HttpCountingProxy::start($upstreamHost, $upstreamPort, $this->app->basePath());

                    $proxyOverride = match ($config->driver) {
                        Driver::PubSub => ['PUBSUB_EMULATOR_HOST' => $proxy->hostPort()],
                        Driver::SnsSqs => ['SPOOLRAIL_AWS_ENDPOINT' => $proxy->url()],
                        default => [],
                    };
                    $env = SuiteSupport::subprocessEnv($config, $consumeContext, $proxyOverride);

                    $workerAlive = true;
                    $strayDetected = false;
                    $consumeHttpCalls = 0;

                    try {
                        $process = SpoolrailProcess::start(
                            ['spoolrail', Workload::SUBSCRIPTION, '--no-interaction'],
                            $env,
                            $config->opcacheCli,
                            $config->jit,
                            $this->app->basePath(),
                        );

                        try {
                            $process->waitForQueueHandoff($backend, $queueName, 1, 30.0);

                            // Capture baseline worker CPU before measuring main drain.
                            $beforeSnapshot = $process->snapshot(capturePhysicalMemory: false);
                            $startCount = $backend->queueLength($queueName);
                            $containerCpuBefore = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);

                            $deadline = hrtime(true) + $config->durationSeconds * 1_000_000_000;
                            $currentCount = $startCount;

                            while ($currentCount < $seeded && hrtime(true) < $deadline) {
                                if (! $process->isRunning()) {
                                    $workerAlive = false;
                                    break;
                                }

                                $nextCount = $backend->queueLength($queueName);
                                if ($nextCount < $currentCount) {
                                    $strayDetected = true;
                                }
                                $currentCount = $nextCount;

                                if ($currentCount >= $seeded) {
                                    break;
                                }

                                usleep(20_000);
                            }

                            $afterCpuSnapshot = $process->snapshot(capturePhysicalMemory: false);
                            $containerCpuAfter = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);
                            $afterMemorySnapshot = $process->snapshot(capturePhysicalMemory: true);
                            $logDelta = $process->laravelLogDeltaBytes();
                        } finally {
                            $stopResult = $process->stopGracefully(15.0);
                        }
                    } finally {
                        $consumeHttpCalls = $proxy->stop();
                    }

                    $consumed = max(0, $currentCount - $startCount);
                    $consumeRpcsPer1k = $currentCount > 0 ? ($consumeHttpCalls / $currentCount) * 1_000.0 : 0.0;
                    $workerCpuUs = $afterCpuSnapshot->workers() !== []
                        ? $afterCpuSnapshot->workerCpuDeltaMicroseconds($beforeSnapshot)
                        : $afterCpuSnapshot->cpuDeltaMicroseconds($beforeSnapshot);
                    $consumeCpuUsPerMsg = ProcessTelemetry::cpuMicrosecondsPerMessage($workerCpuUs, $consumed);

                    $afterRss = $afterMemorySnapshot->workers() !== []
                        ? $afterMemorySnapshot->averageWorkerRssBytes()
                        : $afterMemorySnapshot->root()->rssBytes;
                    $afterPhysical = $afterMemorySnapshot->workers() !== []
                        ? $afterMemorySnapshot->averageWorkerPhysicalBytes()
                        : $afterMemorySnapshot->root()->physicalBytes;

                    if ($containerCpuBefore !== null && $containerCpuAfter !== null) {
                        $emulatorCpu = max(0.0, $containerCpuAfter - $containerCpuBefore);
                        $assessment = ContainerTelemetry::assessEmulatorBound(
                            $primaryContainer,
                            $emulatorCpu,
                            $workerCpuUs / 1_000_000.0,
                        );

                        if ($assessment['emulator_bound']) {
                            $anyEmulatorBound = true;
                        }
                    }

                    $gates[] = $consumed > 0
                        ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.work_count", "Handed off {$consumed} messages (total {$currentCount}/{$seeded}).")
                        : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.work_count", 'Consumer handed off 0 messages.');
                    $gates[] = $backend->verifyHandoffLocks($currentCount, SuiteSupport::HANDOFF_LOCK_PREFIX);
                    $gates[] = $logDelta === 0
                        ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.laravel_log_clean", 'Zero laravel.log growth.')
                        : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes.");
                    $gates[] = $workerAlive
                        ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.worker_alive", 'Consumer stayed alive across measurement.')
                        : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.worker_alive", 'Consumer exited unexpectedly during measurement.');
                    $gates[] = ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                        ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.clean_shutdown", sprintf('Clean exit in %.2fs.', $stopResult->elapsedSeconds))
                        : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled));
                    $gates[] = ! $strayDetected
                        ? VerificationGate::pass("run{$runIndex}.{$payloadLabel}.no_stray_queue_worker", 'Redis queue length stayed monotonic.')
                        : VerificationGate::fail("run{$runIndex}.{$payloadLabel}.no_stray_queue_worker", 'Redis queue shrank while no queue worker should be running.');

                    // Record the consolidated emulator client metrics (zero wall-clock throughput, zero duplicate RSS/physical rows).
                    $metricPrefix = $payloadBytes === 100 ? '' : "{$payloadLabel}.";
                    $workerMemoryBytes = $afterPhysical ?? $afterRss;

                    $metrics["{$metricPrefix}consume_php_cpu_us_per_msg"] = SuiteSupport::metric($consumeCpuUsPerMsg, 'µs/msg', false, 'cpu_time', primary: true);
                    $metrics["{$metricPrefix}consume_http_calls_per_1k"] = SuiteSupport::metric($consumeRpcsPer1k, 'requests/1k', false, 'rpc_count', primary: true);
                    $metrics["{$metricPrefix}publish_php_cpu_us_per_msg"] = SuiteSupport::metric($pubCpuUsPerMsg, 'µs/msg', false, 'cpu_time', primary: true);
                    $metrics["{$metricPrefix}publish_http_calls_per_1k"] = SuiteSupport::metric($rpcsPer1k, 'requests/1k', false, 'rpc_count', primary: true);
                    $metrics["{$metricPrefix}worker_memory_mib"] = SuiteSupport::metric(SuiteSupport::bytesToMiB($workerMemoryBytes), 'MiB', false, 'memory', primary: true);

                    $details[$payloadLabel] = [
                        'published' => $pubCount,
                        'publish_rpc_count' => $pubResult['rpc_count'],
                        'seeded' => $seeded,
                        'consumed' => $consumed,
                        'consume_rpc_count' => $consumeHttpCalls,
                        'total_handoffs' => $currentCount,
                    ];
                } finally {
                    $adapter->cleanupEnvironment($consumeContext);
                }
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
            'emulator_bound' => $anyEmulatorBound,
            'host_contended' => false,
        ];

        return [$runRecord, $gates];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{published: int, elapsed_seconds: float, msg_per_second: float, cpu_us_per_msg: float}
     */
    private function measureTimedPublishThroughput(
        DriverAdapter $adapter,
        array $context,
        int $payloadBytes,
        int $durationSeconds,
    ): array {
        $adapter->publishBatchOrSingle($context, Workload::TOPIC, self::PUBLISH_THROUGHPUT_WARMUP, $payloadBytes);

        $chunkSize = $payloadBytes > 32_768 ? 10 : 50;
        $startedAt = hrtime(true);
        $deadline = $startedAt + $durationSeconds * 1_000_000_000;
        $cpuBefore = $this->processTelemetry->currentProcessCpuMicroseconds();
        $published = 0;

        while (hrtime(true) < $deadline) {
            $batch = $adapter->publishBatchOrSingle($context, Workload::TOPIC, $chunkSize, $payloadBytes);
            $published += $batch['published'];
        }

        $elapsedSeconds = max(0.000_001, (hrtime(true) - $startedAt) / 1_000_000_000.0);
        $cpuDeltaUs = max(0, $this->processTelemetry->currentProcessCpuMicroseconds() - $cpuBefore);

        return [
            'published' => $published,
            'elapsed_seconds' => $elapsedSeconds,
            'msg_per_second' => $published / $elapsedSeconds,
            'cpu_us_per_msg' => ProcessTelemetry::cpuMicrosecondsPerMessage((float) $cpuDeltaUs, $published),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function calibrateBacklog(
        DriverAdapter $adapter,
        BackendStore $backend,
        array $context,
        RunConfig $config,
        string $queueName,
        int $payloadBytes,
        int $prefetch,
    ): int {
        $initialSeed = max(500, min(50_000, intdiv(64 * 1_024 * 1_024, max(100, $payloadBytes))));
        $backend->reset();
        $seeded = $adapter->seedBacklog($context, Workload::TOPIC, $initialSeed, $payloadBytes);

        $env = SuiteSupport::subprocessEnv($config, $context, [
            'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
        ]);

        $process = SpoolrailProcess::start(
            ['spoolrail', Workload::SUBSCRIPTION, '--no-interaction'],
            $env,
            $config->opcacheCli,
            $config->jit,
            $this->app->basePath(),
        );

        try {
            $process->waitForQueueHandoff($backend, $queueName, 1, 30.0);
            $startCount = $backend->queueLength($queueName);
            $startedAt = hrtime(true);
            $deadline = $startedAt + self::CALIBRATION_SECONDS * 1_000_000_000;
            $handled = $startCount;

            while (hrtime(true) < $deadline) {
                if (! $process->isRunning()) {
                    throw new RuntimeException('Consumer exited unexpectedly during backlog calibration.');
                }

                $handled = $backend->queueLength($queueName);
                if ($handled >= $seeded) {
                    break;
                }

                usleep(20_000);
            }

            $finishedAt = hrtime(true);
        } finally {
            $process->stopGracefully(15.0);
        }

        $delta = max(0, $handled - $startCount);
        if ($delta === 0) {
            throw new RuntimeException('Consumption calibration did not hand off any messages.');
        }

        $elapsed = max(0.05, ($finishedAt - $startedAt) / 1_000_000_000.0);
        $requiredSeconds = $config->warmupSeconds + $config->durationSeconds;
        $estimated = (int) ceil(($delta / $elapsed) * $requiredSeconds * self::CONSUMPTION_BACKLOG_HEADROOM);
        $rounded = (int) (ceil(max($initialSeed, $estimated) / 500) * 500);

        // Keep huge-payload backlogs bounded to avoid exhausting Docker RAM.
        $maxBytesBudget = 256 * 1_024 * 1_024;
        $maxByMemory = max(1_000, intdiv($maxBytesBudget, max(100, $payloadBytes)));

        return min($rounded, $maxByMemory);
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  Closure(string): void  $notify
     * @return array{
     *     seeded: int,
     *     consumed: int,
     *     elapsed_seconds: float,
     *     msg_per_second: float,
     *     cpu_us_per_msg: float,
     *     worker_rss_bytes: int,
     *     worker_physical_bytes: int|null,
     *     remaining_ready: int,
     *     backlog_used: int,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureRabbitMqConsume(
        DriverAdapter $adapter,
        BackendStore $backend,
        array $context,
        RunConfig $config,
        string $queueName,
        int $payloadBytes,
        int $prefetch,
        int $initialBacklog,
        string $gatePrefix,
        Closure $notify,
    ): array {
        $backlog = $initialBacklog;

        for ($attempt = 1; ; $attempt++) {
            $backend->reset();

            // Fresh isolated vhost/queue per consume attempt prevents leftover messages from skewing counts.
            $attemptRunId = SuiteSupport::runId(Suite::Throughput, $config->driver, $attempt, "c{$prefetch}");
            $attemptContext = $adapter->prepareIsolatedEnvironment($attemptRunId, [
                'queue_type' => is_string($context['queue_type'] ?? null) ? $context['queue_type'] : 'classic',
                'subscriptions' => 1,
                'active_subscriptions' => 1,
                'prefetch' => $prefetch,
                'processes' => 1,
                'ensure_topology' => true,
            ]);

            try {
                $seeded = $adapter->seedBacklog($attemptContext, Workload::TOPIC, $backlog, $payloadBytes);
                $env = SuiteSupport::subprocessEnv($config, $attemptContext, [
                    'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
                ]);

                $process = SpoolrailProcess::start(
                    ['spoolrail', Workload::SUBSCRIPTION, '--no-interaction'],
                    $env,
                    $config->opcacheCli,
                    $config->jit,
                    $this->app->basePath(),
                );

                $workerAlive = true;
                $strayDetected = false;

                try {
                    // Protocol-direct readiness via Redis queue handoff.
                    $process->waitForQueueHandoff($backend, $queueName, 1, 30.0);

                    if ($config->warmupSeconds > 0) {
                        $warmupDeadline = hrtime(true) + $config->warmupSeconds * 1_000_000_000;
                        while (hrtime(true) < $warmupDeadline) {
                            if (! $process->isRunning()) {
                                $workerAlive = false;
                                break;
                            }
                            usleep(50_000);
                        }
                    }

                    if (! $process->isRunning()) {
                        $workerAlive = false;
                    }

                    // Capture pre-window CPU without physical memory inspection (zero observer effect).
                    $beforeSnapshot = $process->snapshot(capturePhysicalMemory: false);
                    $startQueueLen = $backend->queueLength($queueName);
                    $startedAt = hrtime(true);
                    $endQueueLen = $startQueueLen;
                    $measuredAt = $startedAt;

                    // Timed window: ZERO footprint calls, ZERO broker management polls, ZERO INFO queries.
                    for ($second = 1; $second <= $config->durationSeconds; $second++) {
                        SuiteSupport::sleepUntil($startedAt + $second * 1_000_000_000);

                        if (! $process->isRunning()) {
                            $workerAlive = false;
                            break;
                        }

                        $currentLen = $backend->queueLength($queueName);
                        if ($currentLen < $endQueueLen) {
                            $strayDetected = true;
                        }

                        $endQueueLen = $currentLen;
                        $measuredAt = hrtime(true);
                    }

                    $afterCpuSnapshot = $process->snapshot(capturePhysicalMemory: false);

                    // Capture OS RSS and physical footprint STRICTLY AFTER the timed window ends.
                    $afterMemorySnapshot = $process->snapshot(capturePhysicalMemory: true);
                    $logDelta = $process->laravelLogDeltaBytes();
                } finally {
                    $stopResult = $process->stopGracefully(15.0);
                }

                $queueState = $adapter->inspectQueueState($attemptContext, Workload::SUBSCRIPTION);
                $consumed = max(0, $endQueueLen - $startQueueLen);
                $elapsedSeconds = max(0.000_001, ($measuredAt - $startedAt) / 1_000_000_000.0);
                $nonStarved = ($seeded - $endQueueLen - $prefetch) > 0;

                if (! $nonStarved && $attempt < self::MAX_CONSUMPTION_ATTEMPTS) {
                    $backlog *= 2;
                    $notify("Backlog exhausted on prefetch={$prefetch}; retrying with {$backlog} messages.");

                    continue;
                }

                $workerCpuUs = $afterCpuSnapshot->workers() !== []
                    ? $afterCpuSnapshot->workerCpuDeltaMicroseconds($beforeSnapshot)
                    : $afterCpuSnapshot->cpuDeltaMicroseconds($beforeSnapshot);

                $workerRss = $afterMemorySnapshot->workers() !== []
                    ? $afterMemorySnapshot->averageWorkerRssBytes()
                    : $afterMemorySnapshot->root()->rssBytes;
                $workerPhysical = $afterMemorySnapshot->workers() !== []
                    ? $afterMemorySnapshot->averageWorkerPhysicalBytes()
                    : $afterMemorySnapshot->root()->physicalBytes;

                // Total handoffs in Redis may have incremented slightly between end of window and SIGTERM.
                $finalQueueLen = $backend->queueLength($queueName);

                $gates = [
                    $consumed > 0
                        ? VerificationGate::pass("{$gatePrefix}.work_count", "Consumed {$consumed} messages in ".round($elapsedSeconds, 2).'s.')
                        : VerificationGate::fail("{$gatePrefix}.work_count", 'Consumed 0 messages inside timed window.'),
                    $nonStarved
                        ? VerificationGate::pass("{$gatePrefix}.non_starved_backlog", "Remaining ready={$queueState->ready}, seeded={$seeded}, handed_off={$endQueueLen}.")
                        : VerificationGate::fail("{$gatePrefix}.non_starved_backlog", "Backlog exhausted (seeded={$seeded}, handed_off={$endQueueLen}, prefetch={$prefetch})."),
                    $backend->verifyHandoffLocks($finalQueueLen, SuiteSupport::HANDOFF_LOCK_PREFIX),
                    $logDelta === 0
                        ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                        : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
                    $workerAlive
                        ? VerificationGate::pass("{$gatePrefix}.worker_alive", 'Consumer remained alive across readiness, warmup, and timed window.')
                        : VerificationGate::fail("{$gatePrefix}.worker_alive", 'Consumer process died during measurement.'),
                    ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                        ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs, 0 orphans.', $stopResult->elapsedSeconds))
                        : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
                    ! $strayDetected
                        ? VerificationGate::pass("{$gatePrefix}.no_stray_queue_worker", 'Redis queue length never shrank.')
                        : VerificationGate::fail("{$gatePrefix}.no_stray_queue_worker", 'Redis queue shrank mid-window (stray worker detected).'),
                ];

                return [
                    'seeded' => $seeded,
                    'consumed' => $consumed,
                    'elapsed_seconds' => $elapsedSeconds,
                    'msg_per_second' => $consumed / $elapsedSeconds,
                    'cpu_us_per_msg' => ProcessTelemetry::cpuMicrosecondsPerMessage($workerCpuUs, $consumed),
                    'worker_rss_bytes' => $workerRss,
                    'worker_physical_bytes' => $workerPhysical,
                    'remaining_ready' => $queueState->ready,
                    'backlog_used' => $backlog,
                    'gates' => $gates,
                ];
            } finally {
                $adapter->cleanupEnvironment($attemptContext);
            }
        }
    }

    /**
     * Separate unmeasured profiling pass collecting backend limiter telemetry and actor CPU shares.
     *
     * @return array<string, mixed>
     */
    private function runLimiterProfilePass(
        DriverAdapter $adapter,
        BackendStore $backend,
        RunConfig $config,
        string $queueName,
    ): array {
        $payloadBytes = $config->payloadBytes[0] ?? 100;
        $prefetch = $config->prefetchValues[0] ?? 10;
        $runId = SuiteSupport::runId(Suite::Throughput, $config->driver, 0, 'profile');

        $context = $adapter->prepareIsolatedEnvironment($runId, [
            'queue_type' => 'classic',
            'subscriptions' => 1,
            'active_subscriptions' => 1,
            'prefetch' => $prefetch,
            'processes' => 1,
            'ensure_topology' => true,
        ]);

        try {
            $backend->reset();
            $seedCount = $config->driver->isEmulator() ? 200 : 5_000;
            $adapter->seedBacklog($context, Workload::TOPIC, $seedCount, $payloadBytes);

            $brokerContainers = $adapter->containerNames();
            $backendServices = $config->cacheStore === 'database' ? ['redis', 'mysql'] : ['redis'];
            $backendContainers = ContainerTelemetry::resolveContainers($backendServices);
            $allContainers = array_values(array_unique([...$brokerContainers, ...$backendContainers]));

            $containerCpuBefore = [];
            foreach ($allContainers as $name) {
                $cpu = $this->containerTelemetry->containerCpuSeconds($name);
                if ($cpu !== null) {
                    $containerCpuBefore[$name] = $cpu;
                }
            }

            $env = SuiteSupport::subprocessEnv($config, $context, [
                'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
            ]);

            $process = SpoolrailProcess::start(
                ['spoolrail', Workload::SUBSCRIPTION, '--no-interaction'],
                $env,
                $config->opcacheCli,
                $config->jit,
                $this->app->basePath(),
            );

            try {
                $process->waitForQueueHandoff($backend, $queueName, 1, 30.0);
                $beforeSnapshot = $process->snapshot(capturePhysicalMemory: false);
                $profileSeconds = min(5, $config->durationSeconds);
                SuiteSupport::sleepUntil(hrtime(true) + $profileSeconds * 1_000_000_000);
                $afterSnapshot = $process->snapshot(capturePhysicalMemory: false);
            } finally {
                $process->stopGracefully(15.0);
            }

            $cpuByActor = [
                'php_consumer' => $afterSnapshot->cpuDeltaSeconds($beforeSnapshot),
            ];

            foreach ($allContainers as $name) {
                if (! isset($containerCpuBefore[$name])) {
                    continue;
                }

                $afterCpu = $this->containerTelemetry->containerCpuSeconds($name);
                if ($afterCpu !== null) {
                    $cpuByActor[$name] = max(0.0, $afterCpu - $containerCpuBefore[$name]);
                }
            }

            $backendProfile = $backend->collectLimiterProfile();
            $redisProfile = $config->cacheStore === 'redis' ? $backendProfile : null;
            $mysqlProfile = $config->cacheStore === 'database' ? $backendProfile : null;

            return EnvironmentInspector::buildLimiterProfile(
                cpuSecondsByActor: $cpuByActor,
                redisDelta: $redisProfile,
                mysqlSummary: $mysqlProfile,
            );
        } finally {
            $adapter->cleanupEnvironment($context);
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return non-empty-list<string>
     */
    private function resolveQueueTypes(array $options): array
    {
        $raw = $options['queue_types'] ?? ['classic', 'quorum'];

        if (! is_array($raw) || $raw === []) {
            return ['classic', 'quorum'];
        }

        $resolved = [];
        foreach ($raw as $item) {
            if (! is_string($item) || ! in_array($item, ['classic', 'quorum'], true)) {
                throw new InvalidArgumentException('RabbitMQ queue types must be "classic" and/or "quorum".');
            }
            $resolved[] = $item;
        }

        return array_values(array_unique($resolved));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{0: string, 1: int}
     */
    private function resolveEmulatorUpstream(Driver $driver, array $context): array
    {
        if ($driver === Driver::PubSub) {
            $hostPort = is_string($context['emulator_host'] ?? null) ? $context['emulator_host'] : '127.0.0.1:8086';
            $parts = parse_url("http://$hostPort");
            $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1';
            $port = is_array($parts) && is_int($parts['port'] ?? null) ? $parts['port'] : 8086;

            return [$host, $port];
        }

        $endpoint = is_string($context['endpoint'] ?? null) ? $context['endpoint'] : 'http://127.0.0.1:4567';
        $parts = parse_url($endpoint);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? $parts['host'] : '127.0.0.1';
        $port = is_array($parts) && is_int($parts['port'] ?? null) ? $parts['port'] : 4567;

        return [$host, $port];
    }

    /**
     * Place metrics matching the priority substring first while preserving relative order.
     *
     * @param  array<string, array{value: float, unit: string, higher_is_better: bool, metric_type: string, primary: bool}>  $metrics
     * @return array<string, array{value: float, unit: string, higher_is_better: bool, metric_type: string, primary: bool}>
     */
    private function prioritizeMetrics(array $metrics, string $needle): array
    {
        $primary = [];
        $secondary = [];

        foreach ($metrics as $key => $value) {
            if (str_contains($key, $needle)) {
                $primary[$key] = $value;
            } else {
                $secondary[$key] = $value;
            }
        }

        return [...$primary, ...$secondary];
    }
}
