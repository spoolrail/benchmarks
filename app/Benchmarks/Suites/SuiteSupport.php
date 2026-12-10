<?php

declare(strict_types=1);

namespace App\Benchmarks\Suites;

use App\Benchmarks\Backends\BackendStore;
use App\Benchmarks\Backends\DatabaseBackendStore;
use App\Benchmarks\Backends\RedisBackendStore;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Drivers\DriverAdapter;
use App\Benchmarks\Drivers\PubSubEmulatorAdapter;
use App\Benchmarks\Drivers\RabbitMqDriverAdapter;
use App\Benchmarks\Drivers\SnsSqsEmulatorAdapter;
use App\Benchmarks\Environment\ContainerTelemetry;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Stats\SampleStats;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Config\Repository as ConfigContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

final class SuiteSupport
{
    public const string HANDOFF_LOCK_PREFIX = 'spoolrail:handoff:';

    public const float BYTES_PER_MIB = 1_048_576.0;

    public static function makeAdapter(Application $app, Driver $driver): DriverAdapter
    {
        return match ($driver) {
            Driver::RabbitMq => $app->make(RabbitMqDriverAdapter::class),
            Driver::SnsSqs => $app->make(SnsSqsEmulatorAdapter::class),
            Driver::PubSub => $app->make(PubSubEmulatorAdapter::class),
        };
    }

    public static function makeBackend(
        Application $app,
        Repository $config,
        DatabaseManager $database,
        string $cacheStore,
        string $redisClient,
    ): BackendStore {
        return match ($cacheStore) {
            'redis' => RedisBackendStore::forClient($app, $config, $redisClient),
            'database' => DatabaseBackendStore::forClient($app, $database, $config, $redisClient),
            default => throw new InvalidArgumentException("Unsupported cache store [{$cacheStore}]. Expected 'redis' or 'database'."),
        };
    }

    public static function makeSuite(Application $app, Suite $suite): BenchmarkSuite
    {
        return match ($suite) {
            Suite::Throughput => $app->make(ThroughputSuite::class),
            Suite::Runtime => $app->make(RuntimeSuite::class),
            Suite::Resources => $app->make(ResourcesSuite::class),
            Suite::Memory => $app->make(MemorySuite::class),
            Suite::Outbox => $app->make(OutboxSuite::class),
        };
    }

    /**
     * Parse CLI options and centralized config/benchmarks.php defaults into a RunConfig and suite options array.
     *
     * @return array{config: RunConfig, options: array<string, mixed>}
     */
    public static function buildRunConfig(
        ConfigContract $configRepo,
        string $suiteRaw,
        string $driverRaw,
        string $storeRaw,
        bool $quick,
        ?string $label,
        bool $profile,
    ): array {
        $suite = Suite::tryFrom(strtolower(trim($suiteRaw)));
        if ($suite === null) {
            throw new InvalidArgumentException(sprintf(
                'Invalid suite [%s]. Expected one of: throughput, runtime, resources, memory, outbox.',
                $suiteRaw,
            ));
        }

        $driver = Driver::tryFrom(strtolower(trim($driverRaw)));
        if ($driver === null) {
            throw new InvalidArgumentException(sprintf(
                'Invalid driver [%s]. Expected one of: rabbitmq, snssqs, pubsub.',
                $driverRaw,
            ));
        }

        $storeNormalized = strtolower(trim($storeRaw));
        $cacheStore = match ($storeNormalized) {
            'redis' => 'redis',
            'mysql' => 'database',
            default => throw new InvalidArgumentException("Invalid --store [{$storeRaw}]. Expected 'redis' or 'mysql'."),
        };
        $redisClient = extension_loaded('redis') ? 'phpredis' : 'predis';

        $configuredRuns = max(1, self::configInt($configRepo, 'benchmarks.runs', 5));
        $durationSeconds = match ($suite) {
            Suite::Outbox => self::configInt($configRepo, 'benchmarks.outbox.duration_seconds', 10),
            default => self::configInt($configRepo, 'benchmarks.throughput.duration_seconds', 10),
        };
        $warmupSeconds = match ($suite) {
            Suite::Outbox => self::configInt($configRepo, 'benchmarks.outbox.warmup_seconds', 2),
            default => self::configInt($configRepo, 'benchmarks.throughput.warmup_seconds', 2),
        };
        $payloadBytes = match ($suite) {
            Suite::Outbox => self::configIntList($configRepo, 'benchmarks.outbox.payload_bytes', [100]),
            default => self::configIntList($configRepo, 'benchmarks.throughput.payload_bytes', [100]),
        };
        $queueTypes = self::configStringList($configRepo, 'benchmarks.throughput.queue_types', ['classic', 'quorum']);
        $outboxConcurrency = max(1, self::configInt($configRepo, 'benchmarks.outbox.concurrency', 1));

        $prefetchValues = match ($suite) {
            Suite::Throughput => self::configIntList($configRepo, 'benchmarks.throughput.prefetch', [10, 100]),
            Suite::Runtime => [self::configInt($configRepo, 'benchmarks.runtime.prefetch', 10)],
            Suite::Resources => [self::configInt($configRepo, 'benchmarks.resources.prefetch', 10)],
            Suite::Memory, Suite::Outbox => [10],
        };

        $subscriptions = match ($suite) {
            Suite::Runtime => [self::configInt($configRepo, 'benchmarks.runtime.subscriptions', 14)],
            Suite::Resources => self::configIntList($configRepo, 'benchmarks.resources.subscriptions', [1, 5, 10, 25]),
            default => [1],
        };

        $activeSubscriptions = self::configInt($configRepo, 'benchmarks.runtime.active_subscriptions', 7);
        $processes = match ($suite) {
            Suite::Resources => self::configInt($configRepo, 'benchmarks.resources.processes', 3),
            default => self::configInt($configRepo, 'benchmarks.runtime.processes', 3),
        };
        $soakSeconds = self::configInt($configRepo, 'benchmarks.resources.soak_seconds', 10);
        $handoffDelayUs = self::configInt($configRepo, 'benchmarks.runtime.handoff_delay_microseconds', 0);
        $messagesPerSub = self::configInt($configRepo, 'benchmarks.runtime.messages_per_subscription', 100);

        $runConfig = new RunConfig(
            suite: $suite,
            driver: $driver,
            runs: $quick ? 1 : $configuredRuns,
            quick: $quick,
            durationSeconds: $durationSeconds,
            warmupSeconds: $warmupSeconds,
            payloadBytes: $payloadBytes,
            prefetchValues: $prefetchValues,
            cacheStore: $cacheStore,
            redisClient: $redisClient,
            subscriptions: $subscriptions,
            activeSubscriptions: $activeSubscriptions,
            processes: $processes,
            soakSeconds: $soakSeconds,
            handoffDelayUs: $handoffDelayUs,
            label: $label,
            profile: $profile,
            opcacheCli: true,
            jit: 'disable',
        );

        return [
            'config' => $runConfig,
            'options' => [
                'queue_types' => $queueTypes,
                'messages_per_sub' => $messagesPerSub,
                'outbox_concurrency' => $outboxConcurrency,
            ],
        ];
    }

    public static function runId(Suite $suite, Driver $driver, int $runIndex, string $suffix = ''): string
    {
        $prefix = substr($suite->value, 0, 3).substr($driver->value, 0, 3).$runIndex;
        $cleanSuffix = $suffix !== '' ? preg_replace('/[^a-z0-9]/', '', strtolower($suffix)) ?? '' : '';
        $token = bin2hex(random_bytes(3));

        return $cleanSuffix !== ''
            ? "{$prefix}-{$cleanSuffix}-{$token}"
            : "{$prefix}-{$token}";
    }

    /**
     * Merge production-parity env overrides, driver context env, and suite-specific overrides.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public static function subprocessEnv(RunConfig $config, array $context, array $extra = []): array
    {
        $contextEnv = [];

        if (isset($context['env']) && is_array($context['env'])) {
            foreach ($context['env'] as $key => $value) {
                if (is_string($key) && (is_string($value) || is_int($value) || is_float($value))) {
                    $contextEnv[$key] = (string) $value;
                }
            }
        }

        return array_merge(
            EnvironmentInspector::environmentOverrides(
                redisClient: $config->redisClient,
                cacheStore: $config->cacheStore,
                extra: [
                    'SPOOLRAIL_CONNECTION' => $config->driver->value,
                    'SPOOLRAIL_HANDOFF_IDEMPOTENCY_CACHE_STORE' => $config->cacheStore,
                ],
            ),
            $contextEnv,
            $extra,
        );
    }

    /**
     * Evaluate pre/post host load averages into a verification gate and contention flag.
     *
     * @param  array{0: float, 1: float, 2: float}|null  $preLoad
     * @param  array{0: float, 1: float, 2: float}|null  $postLoad
     * @return array{gate: VerificationGate, contended: bool, reasons: list<string>}
     */
    public static function evaluateHostCleanliness(int $cpuCores, ?array $preLoad, ?array $postLoad): array
    {
        if ($preLoad === null || $postLoad === null) {
            return [
                'gate' => VerificationGate::pass(
                    'host_cleanliness',
                    'Host load average unavailable on this platform.',
                    fatal: false,
                ),
                'contended' => false,
                'reasons' => [],
            ];
        }

        $check = EnvironmentInspector::detectHostContention($cpuCores, $preLoad, $postLoad);

        if ($check['contended']) {
            return [
                'gate' => VerificationGate::fail(
                    'host_cleanliness',
                    implode(', ', $check['reasons']),
                    fatal: false,
                ),
                'contended' => true,
                'reasons' => $check['reasons'],
            ];
        }

        return [
            'gate' => VerificationGate::pass(
                'host_cleanliness',
                sprintf(
                    '1m load %.2f -> %.2f across %d cores',
                    $check['pre_1m'],
                    $check['post_1m'],
                    $check['cpu_cores'],
                ),
                fatal: false,
            ),
            'contended' => false,
            'reasons' => [],
        ];
    }

    /**
     * Aggregate per-run metric records into canonical summary statistics preserving key order.
     *
     * @param  list<array<string, mixed>>  $runs
     * @return array<string, mixed>
     */
    public static function aggregateRunMetrics(array $runs): array
    {
        /** @var array<string, list<float>> $series */
        $series = [];
        /** @var array<string, array{unit: string, higher_is_better: bool, metric_type: string, primary: bool}> $meta */
        $meta = [];

        foreach ($runs as $run) {
            $metrics = $run['metrics'] ?? null;

            if (! is_array($metrics)) {
                continue;
            }

            foreach ($metrics as $key => $entry) {
                if (! is_string($key) || ! is_array($entry)) {
                    continue;
                }

                $value = $entry['value'] ?? null;
                if (! is_int($value) && ! is_float($value)) {
                    continue;
                }

                $series[$key][] = (float) $value;

                if (! isset($meta[$key])) {
                    $meta[$key] = [
                        'unit' => isset($entry['unit']) && is_string($entry['unit']) ? $entry['unit'] : '',
                        'higher_is_better' => isset($entry['higher_is_better']) && is_bool($entry['higher_is_better']) ? $entry['higher_is_better'] : false,
                        'metric_type' => isset($entry['metric_type']) && is_string($entry['metric_type']) ? $entry['metric_type'] : 'wall_clock',
                        'primary' => isset($entry['primary']) && is_bool($entry['primary']) ? $entry['primary'] : true,
                    ];
                }
            }
        }

        $summary = [];

        foreach ($series as $key => $values) {
            $stats = SampleStats::fromValues($values);
            $summary[$key] = array_merge($stats->toArray(), $meta[$key]);
        }

        return $summary;
    }

    /**
     * Build a canonical per-run metric entry.
     *
     * @return array{value: float, unit: string, higher_is_better: bool, metric_type: string, primary: bool}
     */
    public static function metric(
        float $value,
        string $unit,
        bool $higherIsBetter,
        string $metricType,
        bool $primary = true,
    ): array {
        return [
            'value' => round($value, 4),
            'unit' => $unit,
            'higher_is_better' => $higherIsBetter,
            'metric_type' => $metricType,
            'primary' => $primary,
        ];
    }

    /**
     * Sum cumulative container CPU seconds across one or more Docker containers.
     *
     * @param  list<string>  $containerNames
     */
    public static function sumContainerCpuSeconds(ContainerTelemetry $telemetry, array $containerNames): ?float
    {
        $total = 0.0;
        $observed = false;

        foreach ($containerNames as $containerName) {
            $cpu = $telemetry->containerCpuSeconds($containerName);

            if ($cpu !== null) {
                $total += $cpu;
                $observed = true;
            }
        }

        return $observed ? $total : null;
    }

    public static function bytesToMiB(int|float $bytes): float
    {
        return ((float) $bytes) / self::BYTES_PER_MIB;
    }

    public static function formatPayloadLabel(int $bytes): string
    {
        if ($bytes >= 1_024 && $bytes % 1_024 === 0) {
            return intdiv($bytes, 1_024).'KiB';
        }

        return $bytes.'B';
    }

    /**
     * Format payload byte sizes into plain, natural English prose.
     *
     * @param  list<int>  $payloadBytes
     */
    public static function describePayloadSizes(array $payloadBytes): string
    {
        if (count($payloadBytes) === 1) {
            $size = $payloadBytes[0];

            if ($size === 100) {
                return 'small 100-byte JSON messages';
            }

            if ($size >= 1_024 && $size % 1_024 === 0) {
                return sprintf('%d KiB JSON messages', intdiv($size, 1_024));
            }

            return sprintf('%d-byte JSON messages', $size);
        }

        $labels = array_map(
            static fn (int $bytes): string => $bytes >= 1_024 && $bytes % 1_024 === 0
                ? intdiv($bytes, 1_024).' KiB'
                : "{$bytes}-byte",
            $payloadBytes,
        );

        return self::joinNaturalList($labels).' JSON messages';
    }

    /**
     * Join items with commas and "and" for natural English prose.
     *
     * @param  list<string>  $items
     */
    public static function joinNaturalList(array $items): string
    {
        $count = count($items);

        if ($count === 0) {
            return '';
        }

        if ($count === 1) {
            return $items[0];
        }

        if ($count === 2) {
            return "{$items[0]} and {$items[1]}";
        }

        $last = array_pop($items);

        return implode(', ', $items).', and '.$last;
    }

    public static function describeLockStore(string $cacheStore): string
    {
        return $cacheStore === 'database' ? 'MySQL locks' : 'Redis locks';
    }

    public static function sleepUntil(int $targetNanoseconds): void
    {
        while (($remaining = $targetNanoseconds - hrtime(true)) > 0) {
            usleep((int) min(100_000, max(1, intdiv($remaining, 1_000))));
        }
    }

    /**
     * Collect normalized environment metadata for a suite run.
     *
     * @param  list<string>  $containerNames
     * @param  array{0: float, 1: float, 2: float}|null  $preLoad
     * @param  array{0: float, 1: float, 2: float}|null  $postLoad
     * @return array<string, mixed>
     */
    public static function captureEnvironment(
        EnvironmentInspector $inspector,
        RunConfig $config,
        array $containerNames,
        ?array $preLoad,
        ?array $postLoad,
        string $benchmarksPath,
    ): array {
        $environment = $inspector->capture(
            benchmarksPath: $benchmarksPath,
            containerNames: $containerNames,
            preLoadAverage: $preLoad,
            postLoadAverage: $postLoad,
        );

        $environment['subprocess_opcache_cli'] = $config->opcacheCli;
        $environment['subprocess_jit'] = $config->jit;
        $environment['cache_store'] = $config->cacheStore;
        $environment['redis_client'] = $config->redisClient;
        $environment['parity_issues'] = EnvironmentInspector::auditRuntime(
            opcacheCli: $config->opcacheCli,
            appEnv: 'production',
            appDebug: false,
            redisClient: $config->redisClient,
        );

        return $environment;
    }

    private static function configInt(ConfigContract $configRepo, string $key, int $default): int
    {
        $value = $configRepo->get($key, $default);

        return is_int($value) ? $value : $default;
    }

    /**
     * @param  list<int>  $default
     * @return list<int>
     */
    private static function configIntList(ConfigContract $configRepo, string $key, array $default): array
    {
        $raw = $configRepo->get($key);

        if (! is_array($raw) || $raw === []) {
            return $default;
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_int($item) && $item >= 1) {
                $result[] = $item;
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : $default;
    }

    /**
     * @param  list<string>  $default
     * @return list<string>
     */
    private static function configStringList(ConfigContract $configRepo, string $key, array $default): array
    {
        $raw = $configRepo->get($key);

        if (! is_array($raw) || $raw === []) {
            return $default;
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $result[] = strtolower(trim($item));
            }
        }

        return $result !== [] ? array_values(array_unique($result)) : $default;
    }
}
