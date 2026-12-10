<?php

declare(strict_types=1);

namespace App\Benchmarks\Suites;

use App\Benchmarks\Backends\DatabaseBackendStore;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Drivers\DriverAdapter;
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
use RuntimeException;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\SpoolrailManager;

class OutboxSuite implements BenchmarkSuite
{
    private const int STAGING_WARMUP_MESSAGES = 10;

    private const int STAGING_LATENCY_SAMPLES = 100;

    private const int CALIBRATION_SEED_ROWS = 2_000;

    private const int CALIBRATION_SECONDS = 3;

    private const float DRAIN_BACKLOG_HEADROOM = 2.0;

    private const int MAX_DRAIN_ATTEMPTS = 2;

    private const int EMULATOR_SEED_ROWS = 400;

    private const int EMULATOR_TARGET_DRAIN = 150;

    private const int INSERT_CHUNK_SIZE = 500;

    public function __construct(
        private readonly Application $app,
        private readonly Repository $config,
        private readonly DatabaseManager $database,
        private readonly SpoolrailManager $spoolrail,
        private readonly MessageEnvelope $envelope,
        private readonly ContainerTelemetry $containerTelemetry,
        private readonly EnvironmentInspector $environmentInspector,
    ) {}

    public function suite(): Suite
    {
        return Suite::Outbox;
    }

    /**
     * @param  Closure(string): void|null  $progress
     * @param  array<string, mixed>  $options
     */
    public function run(RunConfig $config, ?Closure $progress = null, array $options = []): RunArtifact
    {
        $notify = $progress ?? static function (string $_message): void {};
        $adapter = SuiteSupport::makeAdapter($this->app, $config->driver);
        $dbStore = DatabaseBackendStore::forClient($this->app, $this->database, $this->config, $config->redisClient);
        $payloadBytes = $config->payloadBytes[0] ?? 100;
        $concurrency = isset($options['outbox_concurrency']) && is_int($options['outbox_concurrency']) && $options['outbox_concurrency'] >= 1
            ? $options['outbox_concurrency']
            : 1;

        $notify(sprintf('Checking %s and MySQL outbox availability.', $config->driver->label()));
        $adapter->verifyAvailable();
        $dbStore->ensureOutboxTable();

        $startedAt = CarbonImmutable::now('UTC')->toIso8601String();
        $cpuCores = $this->environmentInspector->cpuCores();
        $preLoad = $this->environmentInspector->loadAverage();

        $runs = [];
        $allGates = [];
        $notes = [];

        if ($config->quick) {
            $notes[] = 'Quick mode (--quick): single-run ballpark only, not valid for A/B verdicts.';
        }

        $calibratedBacklog = null;
        $emulatorBoundObserved = false;

        for ($runIndex = 1; $runIndex <= $config->runs; $runIndex++) {
            $notify(sprintf('Running %s outbox pass %d/%d.', $config->driver->label(), $runIndex, $config->runs));

            [$runRecord, $gates, $calibratedBacklog] = $this->runIteration(
                $adapter,
                $dbStore,
                $config,
                $payloadBytes,
                $concurrency,
                $runIndex,
                $calibratedBacklog,
                $notify,
            );

            if (($runRecord['emulator_bound'] ?? false) === true) {
                $emulatorBoundObserved = true;
            }

            $runs[] = $runRecord;
            array_push($allGates, ...$gates);
        }

        if ($emulatorBoundObserved) {
            $notes[] = 'Emulator container CPU exceeded PHP worker CPU during drain measurement (MySQL staging throughput, client drain CPU, and worker memory metrics remain valid).';
        }

        $limiterProfile = null;
        if ($config->profile) {
            $notify('Running separate unmeasured outbox limiter profiling pass.');
            $limiterProfile = $this->runLimiterProfilePass($adapter, $dbStore, $config, $payloadBytes, $concurrency);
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
        $containerNames = array_values(array_unique([
            ...$adapter->containerNames(),
            ...ContainerTelemetry::resolveContainers(['mysql']),
        ]));

        $environment = SuiteSupport::captureEnvironment(
            $this->environmentInspector,
            $config,
            $containerNames,
            $preLoad,
            $postLoad,
            $this->app->basePath(),
        );

        $payloadDescription = SuiteSupport::describePayloadSizes([$payloadBytes]);

        $scopeStatement = match ($config->driver) {
            Driver::RabbitMq => sprintf(
                'Local MySQL 8.4 outbox table and 3-node RabbitMQ (classic queue) with %s, measuring outbox staging and draining.',
                $payloadDescription,
            ),
            Driver::SnsSqs => sprintf(
                'Local MySQL 8.4 outbox table and MiniStack emulator with %s. Measures MySQL staging and PHP/AWS SDK drain overhead only (no cloud network latency, TLS, IAM, broker disk writes, or throttling).',
                $payloadDescription,
            ),
            Driver::PubSub => sprintf(
                'Local MySQL 8.4 outbox table and Google Pub/Sub emulator with %s. Measures MySQL staging and PHP/Pub/Sub SDK drain overhead only (no cloud network latency, TLS, auth, broker disk writes, or quotas).',
                $payloadDescription,
            ),
        };

        return new RunArtifact(
            suite: Suite::Outbox,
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
     * @param  Closure(string): void  $notify
     * @return array{0: array<string, mixed>, 1: list<VerificationGate>, 2: int|null}
     */
    private function runIteration(
        DriverAdapter $adapter,
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $concurrency,
        int $runIndex,
        ?int $calibratedBacklog,
        Closure $notify,
    ): array {
        $gates = [];

        // 1. Outbox staging (real Spoolrail outbox path into MySQL outbox_publications)
        $notify("Run {$runIndex}: measuring MySQL outbox staging.");
        $staging = $this->measureStaging($dbStore, $config, $payloadBytes, $runIndex);
        array_push($gates, ...$staging['gates']);

        // 2. Outbox drain via `php artisan spoolrail:publish`
        if ($config->driver->isEmulator()) {
            $notify("Run {$runIndex}: measuring {$config->driver->label()} outbox drain client overhead.");
            $drain = $this->measureEmulatorDrain(
                $adapter,
                $dbStore,
                $config,
                $payloadBytes,
                $concurrency,
                $runIndex,
            );
            array_push($gates, ...$drain['gates']);

            $metrics = [
                'outbox_staging_msg_s' => SuiteSupport::metric($staging['msg_per_second'], 'msg/s', true, 'throughput', primary: true),
                'outbox_drain_php_cpu_us_per_msg' => SuiteSupport::metric($drain['cpu_us_per_msg'], 'µs/msg', false, 'cpu_time', primary: true),
                'outbox_worker_memory_mib' => SuiteSupport::metric(SuiteSupport::bytesToMiB($drain['worker_memory_bytes']), 'MiB', false, 'memory', primary: true),
                'outbox_staging_latency_p50_ms' => SuiteSupport::metric($staging['latency_p50_ms'], 'ms', false, 'latency', primary: false),
                'outbox_staging_latency_p95_ms' => SuiteSupport::metric($staging['latency_p95_ms'], 'ms', false, 'latency', primary: false),
            ];

            $runRecord = [
                'run' => $runIndex,
                'driver' => $config->driver->value,
                'metrics' => $metrics,
                'details' => [
                    'staged' => $staging['staged'],
                    'drained' => $drain['drained'],
                    'remaining_rows' => $drain['remaining_rows'],
                ],
                'verification_passed' => (new VerificationReport($gates))->passed(),
                'emulator_bound' => $drain['emulator_bound'],
                'host_contended' => false,
            ];

            return [$runRecord, $gates, $calibratedBacklog];
        }

        if ($calibratedBacklog === null) {
            $notify('Sizing RabbitMQ outbox drain backlog.');
            $calibratedBacklog = $this->calibrateRabbitMqDrainBacklog(
                $adapter,
                $dbStore,
                $config,
                $payloadBytes,
                $concurrency,
            );
        }

        $notify("Run {$runIndex}: measuring RabbitMQ outbox drain throughput.");
        $drain = $this->measureRabbitMqDrain(
            $adapter,
            $dbStore,
            $config,
            $payloadBytes,
            $concurrency,
            $calibratedBacklog,
            $runIndex,
            $notify,
        );
        $calibratedBacklog = max($calibratedBacklog, $drain['backlog_used']);
        array_push($gates, ...$drain['gates']);

        $metrics = [
            'outbox_staging_msg_s' => SuiteSupport::metric($staging['msg_per_second'], 'msg/s', true, 'throughput', primary: true),
            'outbox_drain_msg_s' => SuiteSupport::metric($drain['msg_per_second'], 'msg/s', true, 'throughput', primary: true),
            'outbox_worker_memory_mib' => SuiteSupport::metric(SuiteSupport::bytesToMiB($drain['worker_memory_bytes']), 'MiB', false, 'memory', primary: true),
            'outbox_staging_latency_p50_ms' => SuiteSupport::metric($staging['latency_p50_ms'], 'ms', false, 'latency', primary: false),
            'outbox_staging_latency_p95_ms' => SuiteSupport::metric($staging['latency_p95_ms'], 'ms', false, 'latency', primary: false),
        ];

        $runRecord = [
            'run' => $runIndex,
            'driver' => $config->driver->value,
            'metrics' => $metrics,
            'details' => [
                'staged' => $staging['staged'],
                'seeded' => $drain['seeded'],
                'drained' => $drain['drained'],
                'remaining_rows' => $drain['remaining_rows'],
                'broker_ready' => $drain['broker_ready'],
            ],
            'verification_passed' => (new VerificationReport($gates))->passed(),
            'emulator_bound' => false,
            'host_contended' => false,
        ];

        return [$runRecord, $gates, $calibratedBacklog];
    }

    /**
     * @return array{
     *     staged: int,
     *     msg_per_second: float,
     *     latency_p50_ms: float,
     *     latency_p95_ms: float,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureStaging(
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $runIndex,
    ): array {
        $previousEnabled = $this->config->get('spoolrail.outbox.enabled');
        $previousConnection = $this->config->get('spoolrail.outbox.database_connection');

        $this->config->set('spoolrail.outbox.enabled', true);
        $this->config->set('spoolrail.outbox.database_connection', 'mysql');
        $this->spoolrail->forgetConnection($config->driver->value);

        try {
            $connection = $this->spoolrail->connection($config->driver->value);

            // Warmup staging
            $dbStore->resetOutbox();
            for ($i = 0; $i < self::STAGING_WARMUP_MESSAGES; $i++) {
                $connection->publish(Workload::TOPIC, Workload::message($payloadBytes));
            }

            // Isolated staging latency samples -> p50 and p95
            $dbStore->resetOutbox();
            $latenciesMs = [];
            for ($i = 0; $i < self::STAGING_LATENCY_SAMPLES; $i++) {
                $start = hrtime(true);
                $connection->publish(Workload::TOPIC, Workload::message($payloadBytes));
                $latenciesMs[] = (hrtime(true) - $start) / 1_000_000.0;
            }
            $latStats = SampleStats::fromValues($latenciesMs);

            // Timed staging throughput window
            $dbStore->resetOutbox();
            $startedAt = hrtime(true);
            $deadline = $startedAt + $config->durationSeconds * 1_000_000_000;
            $staged = 0;

            while (hrtime(true) < $deadline) {
                $connection->publish(Workload::TOPIC, Workload::message($payloadBytes));
                $staged++;
            }

            $elapsedSeconds = max(0.000_001, (hrtime(true) - $startedAt) / 1_000_000_000.0);
            $persistedRows = $dbStore->outboxRowCount();

            $gates = [
                ($staged > 0 && $persistedRows === $staged)
                    ? VerificationGate::pass("run{$runIndex}.staging_work_count", "Staged and persisted {$staged} outbox rows in MySQL.")
                    : VerificationGate::fail("run{$runIndex}.staging_work_count", "Expected {$staged} persisted rows in outbox_publications, found {$persistedRows}."),
            ];

            return [
                'staged' => $staged,
                'msg_per_second' => $staged / $elapsedSeconds,
                'latency_p50_ms' => $latStats->median,
                'latency_p95_ms' => $latStats->p95,
                'gates' => $gates,
            ];
        } finally {
            $this->config->set('spoolrail.outbox.enabled', $previousEnabled);
            $this->config->set('spoolrail.outbox.database_connection', $previousConnection);
            $this->spoolrail->forgetConnection($config->driver->value);
            $dbStore->resetOutbox();
        }
    }

    private function calibrateRabbitMqDrainBacklog(
        DriverAdapter $adapter,
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $concurrency,
    ): int {
        $runId = SuiteSupport::runId(Suite::Outbox, $config->driver, 0, 'cal');
        $context = $adapter->prepareIsolatedEnvironment($runId, [
            'queue_type' => 'classic',
            'subscriptions' => 1,
            'active_subscriptions' => 1,
            'ensure_topology' => true,
        ]);

        try {
            $dbStore->resetOutbox();
            $seeded = $this->seedOutboxRows($config->driver, self::CALIBRATION_SEED_ROWS, $payloadBytes);
            $env = $this->outboxSubprocessEnv($config, $context, $concurrency);

            $process = SpoolrailProcess::start(
                ['spoolrail:publish', '--no-interaction'],
                $env,
                $config->opcacheCli,
                $config->jit,
                $this->app->basePath(),
            );

            try {
                $this->waitForFirstDrain($process, $dbStore, $seeded, 30.0);
                $startRows = $dbStore->outboxRowCount();
                $startedAt = hrtime(true);
                $deadline = $startedAt + self::CALIBRATION_SECONDS * 1_000_000_000;
                $currentRows = $startRows;

                while (hrtime(true) < $deadline && $process->isRunning()) {
                    $currentRows = $dbStore->outboxRowCount();
                    if ($currentRows === 0) {
                        break;
                    }
                    usleep(20_000);
                }

                $finishedAt = hrtime(true);
            } finally {
                $process->stopGracefully(15.0);
            }

            $drained = max(0, $startRows - $currentRows);
            if ($drained === 0) {
                throw new RuntimeException('Outbox drain calibration did not drain any rows.');
            }

            $elapsed = max(0.05, ($finishedAt - $startedAt) / 1_000_000_000.0);
            $requiredSeconds = $config->warmupSeconds + $config->durationSeconds;
            $estimated = (int) ceil(($drained / $elapsed) * $requiredSeconds * self::DRAIN_BACKLOG_HEADROOM);

            return (int) (ceil(max(self::CALIBRATION_SEED_ROWS, $estimated) / 500) * 500);
        } finally {
            $dbStore->resetOutbox();
            $adapter->cleanupEnvironment($context);
        }
    }

    /**
     * @param  Closure(string): void  $notify
     * @return array{
     *     seeded: int,
     *     drained: int,
     *     remaining_rows: int,
     *     broker_ready: int,
     *     msg_per_second: float,
     *     worker_memory_bytes: int,
     *     backlog_used: int,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureRabbitMqDrain(
        DriverAdapter $adapter,
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $concurrency,
        int $initialBacklog,
        int $runIndex,
        Closure $notify,
    ): array {
        $backlog = $initialBacklog;

        for ($attempt = 1; ; $attempt++) {
            $runId = SuiteSupport::runId(Suite::Outbox, $config->driver, $runIndex, "d{$attempt}");
            $context = $adapter->prepareIsolatedEnvironment($runId, [
                'queue_type' => 'classic',
                'subscriptions' => 1,
                'active_subscriptions' => 1,
                'ensure_topology' => true,
            ]);

            try {
                $dbStore->resetOutbox();
                $seeded = $this->seedOutboxRows($config->driver, $backlog, $payloadBytes);
                $env = $this->outboxSubprocessEnv($config, $context, $concurrency);

                $process = SpoolrailProcess::start(
                    ['spoolrail:publish', '--no-interaction'],
                    $env,
                    $config->opcacheCli,
                    $config->jit,
                    $this->app->basePath(),
                );

                $workerAlive = true;

                try {
                    $this->waitForFirstDrain($process, $dbStore, $seeded, 30.0);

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

                    $startRows = $dbStore->outboxRowCount();
                    $startedAt = hrtime(true);
                    $endRows = $startRows;
                    $measuredAt = $startedAt;

                    for ($second = 1; $second <= $config->durationSeconds; $second++) {
                        SuiteSupport::sleepUntil($startedAt + $second * 1_000_000_000);

                        if (! $process->isRunning()) {
                            $endRows = $dbStore->outboxRowCount();
                            $measuredAt = hrtime(true);
                            if ($endRows > 0) {
                                $workerAlive = false;
                            }
                            break;
                        }

                        $endRows = $dbStore->outboxRowCount();
                        $measuredAt = hrtime(true);
                    }

                    // Capture OS physical memory STRICTLY AFTER the timed window ends.
                    $afterMemorySnapshot = $process->isRunning()
                        ? $process->snapshot(capturePhysicalMemory: true)
                        : null;
                    $logDelta = $process->laravelLogDeltaBytes();
                } finally {
                    $stopResult = $process->stopGracefully(15.0);
                }

                $nonStarved = $endRows > 0;

                if (! $nonStarved && $attempt < self::MAX_DRAIN_ATTEMPTS) {
                    $backlog *= 2;
                    $notify("Outbox backlog exhausted on run {$runIndex}; retrying with {$backlog} rows.");

                    continue;
                }

                $drained = max(0, $startRows - $endRows);
                $elapsedSeconds = max(0.000_001, ($measuredAt - $startedAt) / 1_000_000_000.0);
                $queueState = $this->waitForBrokerDelivery($adapter, $context, $drained, 10.0);
                $workerMemoryBytes = $afterMemorySnapshot !== null
                    ? ($afterMemorySnapshot->totalPhysicalBytes() ?? $afterMemorySnapshot->totalRssBytes())
                    : 0;

                $gatePrefix = "run{$runIndex}.drain";
                $gates = [
                    $drained > 0
                        ? VerificationGate::pass("{$gatePrefix}.work_count", "Drained {$drained} outbox rows in ".round($elapsedSeconds, 2).'s.')
                        : VerificationGate::fail("{$gatePrefix}.work_count", 'Drained 0 outbox rows during timed window.'),
                    $nonStarved
                        ? VerificationGate::pass("{$gatePrefix}.non_starved_backlog", "Remaining pending rows={$endRows} out of {$seeded} seeded.")
                        : VerificationGate::fail("{$gatePrefix}.non_starved_backlog", "Outbox backlog drained to 0 before window ended (seeded={$seeded})."),
                    $queueState->ready >= $drained
                        ? VerificationGate::pass("{$gatePrefix}.broker_delivery", "Broker queue holds {$queueState->ready} delivered messages.")
                        : VerificationGate::fail("{$gatePrefix}.broker_delivery", "Broker queue holds {$queueState->ready} messages, fewer than {$drained} drained."),
                    $logDelta === 0
                        ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                        : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
                    $workerAlive
                        ? VerificationGate::pass("{$gatePrefix}.worker_alive", 'Outbox publisher stayed alive across warmup and timed window.')
                        : VerificationGate::fail("{$gatePrefix}.worker_alive", 'Outbox publisher exited unexpectedly during measurement.'),
                    ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                        ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs, 0 orphans.', $stopResult->elapsedSeconds))
                        : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
                ];

                return [
                    'seeded' => $seeded,
                    'drained' => $drained,
                    'remaining_rows' => $endRows,
                    'broker_ready' => $queueState->ready,
                    'msg_per_second' => $drained / $elapsedSeconds,
                    'worker_memory_bytes' => $workerMemoryBytes,
                    'backlog_used' => $backlog,
                    'gates' => $gates,
                ];
            } finally {
                $dbStore->resetOutbox();
                $adapter->cleanupEnvironment($context);
            }
        }
    }

    /**
     * @return array{
     *     drained: int,
     *     remaining_rows: int,
     *     cpu_us_per_msg: float,
     *     worker_memory_bytes: int,
     *     emulator_bound: bool,
     *     gates: list<VerificationGate>
     * }
     */
    private function measureEmulatorDrain(
        DriverAdapter $adapter,
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $concurrency,
        int $runIndex,
    ): array {
        $runId = SuiteSupport::runId(Suite::Outbox, $config->driver, $runIndex, 'emu');
        $context = $adapter->prepareIsolatedEnvironment($runId, [
            'subscriptions' => 1,
            'active_subscriptions' => 1,
            'ensure_topology' => true,
        ]);

        try {
            $dbStore->resetOutbox();
            $seedCount = $payloadBytes > 32_768 ? 150 : self::EMULATOR_SEED_ROWS;
            $targetDrain = $payloadBytes > 32_768 ? 60 : self::EMULATOR_TARGET_DRAIN;
            $seeded = $this->seedOutboxRows($config->driver, $seedCount, $payloadBytes);
            $env = $this->outboxSubprocessEnv($config, $context, $concurrency);

            $containerNames = $adapter->containerNames();
            $primaryContainer = $containerNames[0] ?? $config->driver->dockerServiceName();

            $process = SpoolrailProcess::start(
                ['spoolrail:publish', '--no-interaction'],
                $env,
                $config->opcacheCli,
                $config->jit,
                $this->app->basePath(),
            );

            $workerAlive = true;

            try {
                $this->waitForFirstDrain($process, $dbStore, $seeded, 30.0);

                $beforeSnapshot = $process->snapshot(capturePhysicalMemory: false);
                $startRows = $dbStore->outboxRowCount();
                $containerCpuBefore = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);

                $deadline = hrtime(true) + $config->durationSeconds * 1_000_000_000;
                $currentRows = $startRows;

                while (hrtime(true) < $deadline) {
                    if (! $process->isRunning()) {
                        $currentRows = $dbStore->outboxRowCount();
                        if ($currentRows > 0) {
                            $workerAlive = false;
                        }
                        break;
                    }

                    $currentRows = $dbStore->outboxRowCount();
                    if (($startRows - $currentRows) >= $targetDrain || $currentRows <= 20) {
                        break;
                    }

                    usleep(20_000);
                }

                $afterCpuSnapshot = $process->isRunning()
                    ? $process->snapshot(capturePhysicalMemory: false)
                    : $beforeSnapshot;
                $containerCpuAfter = SuiteSupport::sumContainerCpuSeconds($this->containerTelemetry, $containerNames);
                $afterMemorySnapshot = $process->isRunning()
                    ? $process->snapshot(capturePhysicalMemory: true)
                    : $beforeSnapshot;
                $logDelta = $process->laravelLogDeltaBytes();
            } finally {
                $stopResult = $process->stopGracefully(15.0);
            }

            $drained = max(0, $startRows - $currentRows);
            $workerCpuUs = $afterCpuSnapshot->cpuDeltaMicroseconds($beforeSnapshot);
            $cpuUsPerMsg = ProcessTelemetry::cpuMicrosecondsPerMessage($workerCpuUs, $drained);
            $workerMemoryBytes = $afterMemorySnapshot->totalPhysicalBytes() ?? $afterMemorySnapshot->totalRssBytes();

            $emulatorBound = false;
            if ($containerCpuBefore !== null && $containerCpuAfter !== null) {
                $emulatorCpu = max(0.0, $containerCpuAfter - $containerCpuBefore);
                $assessment = ContainerTelemetry::assessEmulatorBound(
                    $primaryContainer,
                    $emulatorCpu,
                    $workerCpuUs / 1_000_000.0,
                );
                $emulatorBound = $assessment['emulator_bound'];
            }

            $gatePrefix = "run{$runIndex}.drain";
            $gates = [
                $drained > 0
                    ? VerificationGate::pass("{$gatePrefix}.work_count", "Drained {$drained} outbox rows to {$config->driver->label()} emulator.")
                    : VerificationGate::fail("{$gatePrefix}.work_count", 'Drained 0 outbox rows during measurement.'),
                $logDelta === 0
                    ? VerificationGate::pass("{$gatePrefix}.laravel_log_clean", 'Zero laravel.log growth.')
                    : VerificationGate::fail("{$gatePrefix}.laravel_log_clean", "laravel.log grew by {$logDelta} bytes."),
                $workerAlive
                    ? VerificationGate::pass("{$gatePrefix}.worker_alive", 'Outbox publisher stayed alive across measurement.')
                    : VerificationGate::fail("{$gatePrefix}.worker_alive", 'Outbox publisher exited unexpectedly during measurement.'),
                ($stopResult->cleanExit && $stopResult->orphansKilled === 0)
                    ? VerificationGate::pass("{$gatePrefix}.clean_shutdown", sprintf('Clean exit in %.2fs, 0 orphans.', $stopResult->elapsedSeconds))
                    : VerificationGate::fail("{$gatePrefix}.clean_shutdown", sprintf('exit=%s, orphans=%d', (string) ($stopResult->exitCode ?? 'null'), $stopResult->orphansKilled)),
            ];

            return [
                'drained' => $drained,
                'remaining_rows' => $currentRows,
                'cpu_us_per_msg' => $cpuUsPerMsg,
                'worker_memory_bytes' => $workerMemoryBytes,
                'emulator_bound' => $emulatorBound,
                'gates' => $gates,
            ];
        } finally {
            $dbStore->resetOutbox();
            $adapter->cleanupEnvironment($context);
        }
    }

    /**
     * Separate unmeasured profiling pass collecting MySQL outbox EXPLAIN plans, durability settings,
     * and per-actor CPU shares across the outbox worker, MySQL, and broker/emulator containers.
     *
     * @return array<string, mixed>
     */
    private function runLimiterProfilePass(
        DriverAdapter $adapter,
        DatabaseBackendStore $dbStore,
        RunConfig $config,
        int $payloadBytes,
        int $concurrency,
    ): array {
        $runId = SuiteSupport::runId(Suite::Outbox, $config->driver, 0, 'profile');
        $context = $adapter->prepareIsolatedEnvironment($runId, [
            'queue_type' => 'classic',
            'subscriptions' => 1,
            'active_subscriptions' => 1,
            'ensure_topology' => true,
        ]);

        try {
            $dbStore->resetOutbox();
            $seedCount = $config->driver->isEmulator() ? 300 : 3_000;
            $seeded = $this->seedOutboxRows($config->driver, $seedCount, $payloadBytes);

            $allContainers = array_values(array_unique([
                ...$adapter->containerNames(),
                ...ContainerTelemetry::resolveContainers(['mysql']),
            ]));

            $containerCpuBefore = [];
            foreach ($allContainers as $name) {
                $cpu = $this->containerTelemetry->containerCpuSeconds($name);
                if ($cpu !== null) {
                    $containerCpuBefore[$name] = $cpu;
                }
            }

            $env = $this->outboxSubprocessEnv($config, $context, $concurrency);
            $process = SpoolrailProcess::start(
                ['spoolrail:publish', '--no-interaction'],
                $env,
                $config->opcacheCli,
                $config->jit,
                $this->app->basePath(),
            );

            try {
                $this->waitForFirstDrain($process, $dbStore, $seeded, 30.0);
                $beforeSnapshot = $process->snapshot(capturePhysicalMemory: false);
                $profileDeadline = hrtime(true) + min(5, $config->durationSeconds) * 1_000_000_000;

                while (hrtime(true) < $profileDeadline && $process->isRunning()) {
                    if ($dbStore->outboxRowCount() <= 20) {
                        break;
                    }
                    usleep(50_000);
                }

                $afterSnapshot = $process->isRunning()
                    ? $process->snapshot(capturePhysicalMemory: false)
                    : $beforeSnapshot;
            } finally {
                $process->stopGracefully(15.0);
            }

            $cpuByActor = [
                'php_outbox_worker' => $afterSnapshot->cpuDeltaSeconds($beforeSnapshot),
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

            return EnvironmentInspector::buildLimiterProfile(
                cpuSecondsByActor: $cpuByActor,
                mysqlSummary: $dbStore->collectOutboxLimiterProfile(),
            );
        } finally {
            $dbStore->resetOutbox();
            $adapter->cleanupEnvironment($context);
        }
    }

    /**
     * Bulk-insert pending rows matching Spoolrail's exact `outbox_publications` schema so drain
     * setup does not bottleneck on single-row Eloquent inserts.
     */
    private function seedOutboxRows(Driver $driver, int $count, int $payloadBytes): int
    {
        $now = CarbonImmutable::now('UTC');
        $timestamp = $now->format('Y-m-d H:i:s');
        $connectionName = $this->config->string('spoolrail.outbox.database_connection', 'mysql');
        $db = $this->database->connection($connectionName);

        $remaining = $count;
        $inserted = 0;

        while ($remaining > 0) {
            $batchSize = min(self::INSERT_CHUNK_SIZE, $remaining);
            $rows = [];

            for ($i = 0; $i < $batchSize; $i++) {
                $message = Workload::message($payloadBytes)->withPublishedAt($now);
                $rows[] = [
                    'connection' => $driver->value,
                    'topic' => Workload::TOPIC,
                    'message' => json_encode($this->envelope->toArray($message), JSON_THROW_ON_ERROR),
                    'headers' => '[]',
                    'ordering_key' => null,
                    'last_error' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }

            $db->table('outbox_publications')->insert($rows);
            $inserted += $batchSize;
            $remaining -= $batchSize;
        }

        return $inserted;
    }

    private function waitForFirstDrain(
        SpoolrailProcess $process,
        DatabaseBackendStore $dbStore,
        int $initialRows,
        float $timeoutSeconds,
    ): void {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        do {
            $current = $dbStore->outboxRowCount();
            if ($current < $initialRows) {
                return;
            }

            if (! $process->isRunning()) {
                throw new RuntimeException(
                    'Outbox publisher exited before draining any rows. '
                    .trim($process->stderr().' '.$process->stdout()),
                );
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('Timed out waiting for spoolrail:publish to drain the first outbox row.');
    }

    /**
     * Poll RabbitMQ Management API until its ~5s stats counter reflects delivered messages.
     *
     * @param  array<string, mixed>  $context
     */
    private function waitForBrokerDelivery(
        DriverAdapter $adapter,
        array $context,
        int $minReady,
        float $timeoutSeconds,
    ): QueueState {
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);
        $state = $adapter->inspectQueueState($context, Workload::SUBSCRIPTION);

        while ($state->ready < $minReady && hrtime(true) < $deadline) {
            usleep(250_000);
            $state = $adapter->inspectQueueState($context, Workload::SUBSCRIPTION);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, string>
     */
    private function outboxSubprocessEnv(RunConfig $config, array $context, int $concurrency): array
    {
        return SuiteSupport::subprocessEnv($config, $context, [
            'SPOOLRAIL_OUTBOX' => 'true',
            'SPOOLRAIL_OUTBOX_DATABASE_CONNECTION' => 'mysql',
            'SPOOLRAIL_OUTBOX_CONCURRENCY' => (string) $concurrency,
        ]);
    }
}
