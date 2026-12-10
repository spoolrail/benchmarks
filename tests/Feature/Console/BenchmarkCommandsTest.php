<?php

declare(strict_types=1);

use App\Benchmarks\Comparison\ComparisonRunner;
use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Reporting\ReportWriter;
use App\Benchmarks\Stats\MetricComparison;
use App\Benchmarks\Stats\SampleStats;
use App\Benchmarks\Stats\Verdict;
use App\Benchmarks\Suites\OutboxSuite;
use App\Benchmarks\Suites\ThroughputSuite;
use App\Console\Commands\BenchmarkCommand;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Process\Process;

function makeSampleRunArtifact(
    Suite $suite,
    Driver $driver,
    array $summary,
    ?VerificationReport $verification = null,
    bool $quick = false,
): RunArtifact {
    return new RunArtifact(
        suite: $suite,
        driver: $driver,
        label: 'test',
        quick: $quick,
        startedAt: '2026-12-10T20:00:00+00:00',
        finishedAt: '2026-12-10T20:00:15+00:00',
        environment: ['php_version' => PHP_VERSION],
        config: new RunConfig(suite: $suite, driver: $driver, runs: $quick ? 1 : 5, quick: $quick),
        runs: [[
            'run' => 1,
            'driver' => $driver->value,
            'metrics' => [
                'classic.consume_p10_msg_s' => [
                    'value' => 1500.0,
                    'unit' => 'msg/s',
                    'higher_is_better' => true,
                    'metric_type' => 'throughput',
                    'primary' => true,
                ],
            ],
        ]],
        summary: $summary,
        verification: $verification ?? new VerificationReport([VerificationGate::pass('work_count', 'ok')]),
        scopeStatement: 'Local 3-node RabbitMQ (classic and quorum queues) with small 100-byte JSON messages and Redis locks.',
    );
}

test('benchmark command rejects invalid suite, driver, and store', function (): void {
    $this->artisan('benchmark', ['suite' => 'invalid'])
        ->expectsOutputToContain('Invalid suite')
        ->assertExitCode(2);

    $this->artisan('benchmark', ['suite' => 'all'])
        ->expectsOutputToContain('Invalid suite')
        ->assertExitCode(2);

    $this->artisan('benchmark', ['suite' => 'throughput', '--driver' => 'kafka'])
        ->expectsOutputToContain('Invalid driver')
        ->assertExitCode(2);

    $this->artisan('benchmark', ['suite' => 'throughput', '--driver' => 'all'])
        ->expectsOutputToContain('Invalid driver')
        ->assertExitCode(2);

    $this->artisan('benchmark', ['suite' => 'throughput', '--store' => 'sqlite'])
        ->expectsOutputToContain('Invalid --store')
        ->assertExitCode(2);
});

test('benchmark command writes Markdown-only report and prints plain-English terminal summary', function (): void {
    $tempReportDir = rtrim(sys_get_temp_dir(), '/').'/bench-cmd-run-'.bin2hex(random_bytes(4));
    mkdir($tempReportDir, 0755, true);

    try {
        $this->app->instance(ReportWriter::class, new ReportWriter($tempReportDir));

        /** @var list<RunConfig> $capturedConfigs */
        $capturedConfigs = [];
        $failGate = false;

        $suiteMock = Mockery::mock(ThroughputSuite::class);
        $suiteMock->shouldReceive('run')->andReturnUsing(
            static function (RunConfig $config, ?Closure $progress, array $options) use (&$capturedConfigs, &$failGate): RunArtifact {
                $capturedConfigs[] = $config;

                $verification = $failGate
                    ? new VerificationReport([VerificationGate::fail('handoff_locks', 'Missing locks')])
                    : new VerificationReport([VerificationGate::pass('handoff_locks', 'Matched')]);

                return makeSampleRunArtifact(
                    $config->suite,
                    $config->driver,
                    [
                        'classic.consume_p10_msg_s' => [
                            'median' => 1500.0,
                            'min' => 1480.0,
                            'max' => 1520.0,
                            'unit' => 'msg/s',
                            'metric_type' => 'throughput',
                            'primary' => true,
                        ],
                        'classic.worker_memory_mib' => [
                            'median' => 39.7,
                            'min' => 39.2,
                            'max' => 40.1,
                            'unit' => 'MiB',
                            'metric_type' => 'memory',
                            'primary' => false,
                        ],
                    ],
                    $verification,
                    $config->quick,
                );
            },
        );
        $this->app->instance(ThroughputSuite::class, $suiteMock);

        // Quick pass skips limiter profile and writes ONLY .md (no .json in report dir).
        $this->artisan('benchmark', [
            'suite' => 'throughput',
            '--driver' => 'rabbitmq',
            '--quick' => true,
            '--label' => 'smoke',
        ])
            ->expectsOutputToContain('Consume throughput, prefetch 10 (classic)')
            ->expectsOutputToContain('1-run quick check')
            ->expectsOutputToContain('**Checks:** Passed (1/1).')
            ->expectsOutputToContain('Report:')
            ->assertExitCode(0);

        expect(glob($tempReportDir.'/*.md') ?: [])->toHaveCount(1);
        expect(glob($tempReportDir.'/*.json') ?: [])->toHaveCount(0);

        expect($capturedConfigs[0]->quick)->toBeTrue();
        expect($capturedConfigs[0]->runs)->toBe(1);
        expect($capturedConfigs[0]->profile)->toBeFalse();
        expect($capturedConfigs[0]->durationSeconds)->toBe(10);
        expect($capturedConfigs[0]->warmupSeconds)->toBe(2);
        expect($capturedConfigs[0]->prefetchValues)->toBe([10, 100]);

        // Full pass with --store=mysql uses config benchmarks.runs=5, enables limiter profile, and maps to database store.
        $this->artisan('benchmark', [
            'suite' => 'throughput',
            '--store' => 'mysql',
        ])->assertExitCode(0);

        expect($capturedConfigs[1]->quick)->toBeFalse();
        expect($capturedConfigs[1]->runs)->toBe(5);
        expect($capturedConfigs[1]->profile)->toBeTrue();
        expect($capturedConfigs[1]->cacheStore)->toBe('database');

        // Fatal verification gate failure still writes Markdown report but exits non-zero.
        $failGate = true;
        $this->artisan('benchmark', ['suite' => 'throughput', '--quick' => true])
            ->expectsOutputToContain('**Checks:** Failed')
            ->assertExitCode(1);
    } finally {
        foreach (glob($tempReportDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tempReportDir);
    }
});

test('benchmark:compare enforces minimum 5 runs from config and writes Markdown-only comparison report', function (): void {
    config()->set('benchmarks.runs', 4);
    $this->artisan('benchmark:compare')
        ->expectsOutputToContain('at least 5 interleaved runs per side')
        ->assertExitCode(2);

    config()->set('benchmarks.runs', 5);
    $tempReportDir = rtrim(sys_get_temp_dir(), '/').'/bench-cmd-cmp-'.bin2hex(random_bytes(4));
    mkdir($tempReportDir, 0755, true);

    try {
        $this->app->instance(ReportWriter::class, new ReportWriter($tempReportDir));

        $capturedBase = null;
        $capturedCandidate = null;
        $capturedConfig = null;

        $fakeComparison = new ComparisonArtifact(
            suite: Suite::Throughput,
            driver: Driver::RabbitMq,
            baseRef: 'main',
            candidateRef: '../spoolrail',
            interleavedOrder: ['base', 'candidate', 'base', 'candidate', 'base', 'candidate', 'base', 'candidate', 'base', 'candidate'],
            runsPerSide: 5,
            environment: ['php_version' => PHP_VERSION],
            config: new RunConfig(suite: Suite::Throughput, driver: Driver::RabbitMq, runs: 5, profile: true),
            baseRuns: [],
            candidateRuns: [],
            metrics: [
                new MetricComparison(
                    metric: 'classic.consume_p10_msg_s',
                    unit: 'msg/s',
                    higherIsBetter: true,
                    metricType: 'throughput',
                    base: SampleStats::fromValues([1000.0, 1005.0, 1010.0, 998.0, 1002.0]),
                    candidate: SampleStats::fromValues([1400.0, 1410.0, 1405.0, 1395.0, 1415.0]),
                    absoluteDelta: 403.0,
                    percentDelta: 40.2,
                    rangesOverlap: false,
                    pValue: 0.0079,
                    verdict: Verdict::Faster,
                ),
            ],
            verdict: Verdict::Faster,
            limiterSummary: 'Dominant CPU consumer: php_consumer (56.5%).',
            scopeStatement: 'Local 3-node RabbitMQ (classic and quorum queues) with small 100-byte JSON messages and Redis locks.',
        );

        $runner = new class($this->app, $fakeComparison, $capturedBase, $capturedCandidate, $capturedConfig) extends ComparisonRunner
        {
            private ?string $capturedBase;

            private ?string $capturedCandidate;

            private ?RunConfig $capturedConfig;

            public function __construct(
                Application $app,
                private readonly ComparisonArtifact $artifact,
                ?string &$capturedBase,
                ?string &$capturedCandidate,
                ?RunConfig &$capturedConfig,
            ) {
                parent::__construct($app);
                $this->capturedBase = &$capturedBase;
                $this->capturedCandidate = &$capturedCandidate;
                $this->capturedConfig = &$capturedConfig;
            }

            public function run(
                RunConfig $config,
                string $baseRef,
                string $candidateRef,
                ?Closure $progress = null,
                array $options = [],
            ): ComparisonArtifact {
                $this->capturedBase = $baseRef;
                $this->capturedCandidate = $candidateRef;
                $this->capturedConfig = $config;

                return $this->artifact;
            }
        };

        $this->app->instance(ComparisonRunner::class, $runner);

        $this->artisan('benchmark:compare')
            ->expectsOutputToContain('Faster: Consume throughput, prefetch 10 (classic)')
            ->expectsOutputToContain('Report:')
            ->assertExitCode(0);

        expect($capturedBase)->toBe('main');
        expect($capturedCandidate)->toEndWith('/spoolrail');
        expect($capturedConfig?->profile)->toBeTrue();
        expect($capturedConfig?->runs)->toBe(5);
        expect(glob($tempReportDir.'/*-compare-*.md') ?: [])->toHaveCount(1);
        expect(glob($tempReportDir.'/*.json') ?: [])->toHaveCount(0);
    } finally {
        foreach (glob($tempReportDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tempReportDir);
    }
});

test('benchmark:memory-probe rejects unknown drivers', function (): void {
    $this->artisan('benchmark:memory-probe', ['--driver' => 'unknown'])
        ->expectsOutputToContain('Invalid driver')
        ->assertExitCode(2);
});

test('benchmark command supports outbox suite and builds production-parity subprocess spec', function (): void {
    $tempReportDir = rtrim(sys_get_temp_dir(), '/').'/bench-cmd-outbox-'.bin2hex(random_bytes(4));
    mkdir($tempReportDir, 0755, true);

    try {
        $this->app->instance(ReportWriter::class, new ReportWriter($tempReportDir));

        $capturedConfig = null;
        $capturedOptions = null;

        $outboxMock = Mockery::mock(OutboxSuite::class);
        $outboxMock->shouldReceive('run')->once()->andReturnUsing(
            static function (RunConfig $config, ?Closure $progress, array $options) use (&$capturedConfig, &$capturedOptions): RunArtifact {
                $capturedConfig = $config;
                $capturedOptions = $options;

                return makeSampleRunArtifact(
                    Suite::Outbox,
                    $config->driver,
                    [
                        'outbox_staging_msg_s' => [
                            'median' => 450.0,
                            'min' => 440.0,
                            'max' => 460.0,
                            'unit' => 'msg/s',
                            'metric_type' => 'throughput',
                            'primary' => true,
                        ],
                        'outbox_drain_msg_s' => [
                            'median' => 380.0,
                            'min' => 370.0,
                            'max' => 390.0,
                            'unit' => 'msg/s',
                            'metric_type' => 'throughput',
                            'primary' => true,
                        ],
                        'outbox_worker_memory_mib' => [
                            'median' => 41.2,
                            'min' => 40.8,
                            'max' => 41.5,
                            'unit' => 'MiB',
                            'metric_type' => 'memory',
                            'primary' => true,
                        ],
                    ],
                    quick: $config->quick,
                );
            },
        );
        $this->app->instance(OutboxSuite::class, $outboxMock);

        $this->artisan('benchmark', [
            'suite' => 'outbox',
            '--driver' => 'rabbitmq',
            '--quick' => true,
            '--label' => 'obx',
        ])
            ->expectsOutputToContain('Outbox staging throughput')
            ->expectsOutputToContain('Outbox drain throughput')
            ->expectsOutputToContain('Outbox worker memory')
            ->expectsOutputToContain('Report:')
            ->assertExitCode(0);

        expect($capturedConfig?->suite)->toBe(Suite::Outbox);
        expect($capturedOptions['outbox_concurrency'] ?? null)->toBe(1);

        // Verify production-parity subprocess command & env spec enforce opcache + APP_ENV=production.
        $command = new BenchmarkCommand;
        $spec = $command->buildSubprocessSpec(
            app: $this->app,
            config: new RunConfig(
                suite: Suite::Outbox,
                driver: Driver::RabbitMq,
                runs: 5,
                quick: false,
                label: 'parity',
                profile: true,
                opcacheCli: true,
                jit: 'disable',
            ),
            storeRaw: 'redis',
            tempFile: '/tmp/slot.json',
        );

        expect($spec['command'])->toContain('opcache.enable_cli=1');
        expect($spec['command'])->toContain('benchmark:_slot');
        expect($spec['command'])->toContain('outbox');
        expect($spec['command'])->toContain('--label=parity');
        expect($spec['command'])->not->toContain('--quick');
        expect($spec['env']['APP_ENV'])->toBe('production');
        expect($spec['env']['APP_DEBUG'])->toBe('false');

        // Confirm a real PHP child process launched with those flags & env sees production parity despite .env APP_ENV=local.
        $probe = new Process(
            [
                PHP_BINARY,
                '-d', 'opcache.enable_cli=1',
                '-d', 'opcache.jit=disable',
                '-r', 'echo json_encode(["opcache" => ini_get("opcache.enable_cli"), "env" => getenv("APP_ENV"), "debug" => getenv("APP_DEBUG")]);',
            ],
            $this->app->basePath(),
            $spec['env'],
        );
        $probe->mustRun();
        $decoded = json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        expect($decoded['opcache'])->toBe('1');
        expect($decoded['env'])->toBe('production');
        expect($decoded['debug'])->toBe('false');
    } finally {
        foreach (glob($tempReportDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tempReportDir);
    }
});
