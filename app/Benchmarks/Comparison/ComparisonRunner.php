<?php

declare(strict_types=1);

namespace App\Benchmarks\Comparison;

use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Reporting\MarkdownReportRenderer;
use App\Benchmarks\Stats\MetricComparison;
use App\Benchmarks\Stats\VerdictClassifier;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

class ComparisonRunner
{
    /**
     * @param  (Closure(RunConfig, array<string, mixed>): RunArtifact)|null  $slotRunner
     */
    public function __construct(
        private readonly Application $app,
        private readonly SpoolrailSnapshotter $snapshotter = new SpoolrailSnapshotter,
        private readonly VerdictClassifier $classifier = new VerdictClassifier,
        private readonly EnvironmentInspector $environmentInspector = new EnvironmentInspector,
        private readonly ?Closure $slotRunner = null,
    ) {}

    /**
     * Execute a strictly interleaved A/B benchmark comparison (base, candidate, ...) across at least 5 runs per side.
     *
     * @param  Closure(string): void|null  $progress
     * @param  array<string, mixed>  $options
     */
    public function run(
        RunConfig $config,
        string $baseRef,
        string $candidateRef,
        ?Closure $progress = null,
        array $options = [],
    ): ComparisonArtifact {
        if ($config->quick || $config->runs < VerdictClassifier::MIN_RUNS_PER_SIDE) {
            throw new InvalidArgumentException(sprintf(
                'Interleaved A/B comparisons require at least %d runs per side (got %d%s).',
                VerdictClassifier::MIN_RUNS_PER_SIDE,
                $config->runs,
                $config->quick ? ', --quick is not allowed for comparisons' : '',
            ));
        }

        $notify = $progress ?? static function (string $_message): void {};

        $notify(sprintf('Preparing isolated Spoolrail snapshots for base [%s] and candidate [%s].', $baseRef, $candidateRef));
        $resolvedRefs = $this->snapshotter->prepare($baseRef, $candidateRef);

        $schedule = $this->buildInterleavedSchedule($config->runs);
        $cpuCores = $this->environmentInspector->cpuCores();
        $preLoad = $this->environmentInspector->loadAverage();

        /** @var list<RunArtifact> $baseArtifacts */
        $baseArtifacts = [];
        /** @var list<RunArtifact> $candidateArtifacts */
        $candidateArtifacts = [];
        $limiterSummary = null;

        try {
            $singleRunConfig = new RunConfig(
                suite: $config->suite,
                driver: $config->driver,
                runs: 1,
                quick: false,
                durationSeconds: $config->durationSeconds,
                warmupSeconds: $config->warmupSeconds,
                payloadBytes: $config->payloadBytes,
                prefetchValues: $config->prefetchValues,
                cacheStore: $config->cacheStore,
                redisClient: $config->redisClient,
                subscriptions: $config->subscriptions,
                activeSubscriptions: $config->activeSubscriptions,
                processes: $config->processes,
                soakSeconds: $config->soakSeconds,
                handoffDelayUs: $config->handoffDelayUs,
                label: $config->label,
                profile: false,
                opcacheCli: $config->opcacheCli,
                jit: $config->jit,
            );

            $totalSlots = count($schedule);

            foreach ($schedule as $slotIndex => $side) {
                $slotNumber = $slotIndex + 1;
                $pairNumber = intdiv($slotIndex, 2) + 1;

                $notify(sprintf(
                    'Interleaved slot %d/%d (pair %d/%d): activating %s and running %s suite.',
                    $slotNumber,
                    $totalSlots,
                    $pairNumber,
                    $config->runs,
                    $side,
                    $config->suite->value,
                ));

                $this->snapshotter->activate($side);
                $artifact = $this->executeSlot($singleRunConfig, $options);

                if ($side === 'base') {
                    $baseArtifacts[] = $artifact;
                } else {
                    $candidateArtifacts[] = $artifact;
                }
            }

            if ($config->profile && in_array($config->suite, [Suite::Throughput, Suite::Outbox], true)) {
                $notify('Running separate unmeasured limiter profile on candidate.');
                $this->snapshotter->activate('candidate');
                $profileConfig = new RunConfig(
                    suite: $config->suite,
                    driver: $config->driver,
                    runs: 1,
                    quick: false,
                    durationSeconds: min(5, $config->durationSeconds),
                    warmupSeconds: min(1, $config->warmupSeconds),
                    payloadBytes: [$config->payloadBytes[0] ?? 100],
                    prefetchValues: [$config->prefetchValues[0] ?? 10],
                    cacheStore: $config->cacheStore,
                    redisClient: $config->redisClient,
                    subscriptions: $config->subscriptions,
                    activeSubscriptions: $config->activeSubscriptions,
                    processes: $config->processes,
                    soakSeconds: min(2, $config->soakSeconds),
                    handoffDelayUs: $config->handoffDelayUs,
                    label: $config->label,
                    profile: true,
                    opcacheCli: $config->opcacheCli,
                    jit: $config->jit,
                );
                $profileArtifact = $this->executeSlot($profileConfig, $options);
                if (is_array($profileArtifact->limiterProfile) && $profileArtifact->limiterProfile !== []) {
                    $limiterSummary = (new MarkdownReportRenderer)->formatLimiterSummary($profileArtifact->limiterProfile);
                }
            }
        } finally {
            $notify('Restoring original Spoolrail package symlink and Composer autoloader.');
            $this->snapshotter->restore();
        }

        $postLoad = $this->environmentInspector->loadAverage();

        $hostContended = false;
        if ($preLoad !== null && $postLoad !== null) {
            $hostContended = EnvironmentInspector::detectHostContention($cpuCores, $preLoad, $postLoad)['contended'];
        }

        return $this->assembleArtifact(
            config: $config,
            baseRef: $resolvedRefs['base_ref'],
            candidateRef: $resolvedRefs['candidate_ref'],
            interleavedOrder: $schedule,
            baseArtifacts: $baseArtifacts,
            candidateArtifacts: $candidateArtifacts,
            hostContended: $hostContended,
            limiterSummary: $limiterSummary,
            preLoad: $preLoad,
            postLoad: $postLoad,
        );
    }

    /**
     * Execute one isolated comparison slot in a fresh PHP subprocess (or custom test closure)
     * so swapped Spoolrail classes and rebuilt autoloaders load cleanly with zero cross-run bleed.
     *
     * @param  array<string, mixed>  $options
     */
    private function executeSlot(RunConfig $config, array $options): RunArtifact
    {
        if ($this->slotRunner !== null) {
            return ($this->slotRunner)($config, $options);
        }

        $tempFile = rtrim(sys_get_temp_dir(), '/').'/spoolrail-bench-slot-'.bin2hex(random_bytes(6)).'.json';
        $storeOption = $config->cacheStore === 'database' ? 'mysql' : 'redis';

        $command = [
            PHP_BINARY,
            ...EnvironmentInspector::phpCliFlags($config->opcacheCli, $config->jit),
            $this->app->basePath('artisan'),
            'benchmark:_slot',
            $config->suite->value,
            '--driver='.$config->driver->value,
            '--store='.$storeOption,
            '--single',
            '--output-json='.$tempFile,
            '--no-interaction',
        ];

        if ($config->profile) {
            $command[] = '--profile';
        }

        $env = EnvironmentInspector::environmentOverrides(
            redisClient: $config->redisClient,
            cacheStore: $config->cacheStore,
        );

        $process = new Process($command, $this->app->basePath(), $env, timeout: null);

        try {
            $process->run();

            if (! is_readable($tempFile)) {
                throw new RuntimeException(sprintf(
                    'Benchmark subprocess failed (exit %s) without writing slot data: %s %s',
                    (string) ($process->getExitCode() ?? 'null'),
                    trim($process->getErrorOutput()),
                    trim($process->getOutput()),
                ));
            }

            $raw = file_get_contents($tempFile);
            if (! is_string($raw)) {
                throw new RuntimeException("Could not read temporary slot file [{$tempFile}].");
            }

            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new RuntimeException('Temporary slot file did not decode to an array.');
            }

            /** @var array<string, mixed> $decoded */
            return RunArtifact::fromSlotArray($decoded, $config);
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * @return list<string>
     */
    private function buildInterleavedSchedule(int $runsPerSide): array
    {
        $schedule = [];

        for ($i = 0; $i < $runsPerSide; $i++) {
            $schedule[] = 'base';
            $schedule[] = 'candidate';
        }

        return $schedule;
    }

    /**
     * @param  list<string>  $interleavedOrder
     * @param  list<RunArtifact>  $baseArtifacts
     * @param  list<RunArtifact>  $candidateArtifacts
     * @param  array{0: float, 1: float, 2: float}|null  $preLoad
     * @param  array{0: float, 1: float, 2: float}|null  $postLoad
     */
    private function assembleArtifact(
        RunConfig $config,
        string $baseRef,
        string $candidateRef,
        array $interleavedOrder,
        array $baseArtifacts,
        array $candidateArtifacts,
        bool $hostContended,
        ?string $limiterSummary,
        ?array $preLoad,
        ?array $postLoad,
    ): ComparisonArtifact {
        $baseRuns = [];
        $candidateRuns = [];
        $verificationPassed = true;
        $verificationFailureReasons = [];
        $emulatorBound = false;

        foreach (['base' => $baseArtifacts, 'candidate' => $candidateArtifacts] as $side => $artifacts) {
            foreach ($artifacts as $idx => $artifact) {
                if (! $artifact->verification->passed()) {
                    $verificationPassed = false;
                    foreach ($artifact->verification->failureReasons() as $reason) {
                        $verificationFailureReasons[] = sprintf('%s run %d: %s', $side, $idx + 1, $reason);
                    }
                }

                foreach ($artifact->runs as $run) {
                    if (($run['host_contended'] ?? false) === true) {
                        $hostContended = true;
                    }
                    if (($run['emulator_bound'] ?? false) === true) {
                        $emulatorBound = true;
                    }

                    if ($side === 'base') {
                        $baseRuns[] = $run;
                    } else {
                        $candidateRuns[] = $run;
                    }
                }
            }
        }

        $baseSeries = $this->extractMetricSeries($baseRuns);
        $candidateSeries = $this->extractMetricSeries($candidateRuns);

        $runtimeIssues = EnvironmentInspector::auditRuntime(
            opcacheCli: $config->opcacheCli,
            appEnv: 'production',
            appDebug: false,
            redisClient: null,
        );
        $tuned = $runtimeIssues === [];

        /** @var list<MetricComparison> $comparisons */
        $comparisons = [];

        foreach ($baseSeries as $metricKey => $baseEntry) {
            if (! isset($candidateSeries[$metricKey])) {
                continue;
            }

            $candidateEntry = $candidateSeries[$metricKey];

            $comparisons[] = $this->classifier->classify(
                metric: $metricKey,
                unit: $baseEntry['unit'],
                higherIsBetter: $baseEntry['higher_is_better'],
                baseValues: $baseEntry['values'],
                candidateValues: $candidateEntry['values'],
                metricType: $baseEntry['metric_type'],
                verificationPassed: $verificationPassed,
                verificationFailureReasons: $verificationFailureReasons,
                hostContentionDetected: $hostContended,
                emulatorBound: $emulatorBound,
                interleaved: true,
                tuned: $tuned,
                limiterIdentified: true,
            );
        }

        $overall = $this->classifier->classifyOverall($comparisons);

        $environment = $baseArtifacts[0]->environment ?? [];
        if ($preLoad !== null) {
            $environment['load_average_pre'] = $preLoad;
        }
        if ($postLoad !== null) {
            $environment['load_average_post'] = $postLoad;
        }

        $scopeStatement = $baseArtifacts[0]->scopeStatement ?? '';

        return new ComparisonArtifact(
            suite: $config->suite,
            driver: $config->driver,
            baseRef: $baseRef,
            candidateRef: $candidateRef,
            interleavedOrder: $interleavedOrder,
            runsPerSide: $config->runs,
            environment: $environment,
            config: $config,
            baseRuns: $baseRuns,
            candidateRuns: $candidateRuns,
            metrics: $comparisons,
            verdict: $overall['verdict'],
            inconclusiveReasons: $overall['reasons'],
            limiterSummary: $limiterSummary,
            scopeStatement: $scopeStatement,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $runs
     * @return array<string, array{values: list<float>, unit: string, higher_is_better: bool, metric_type: string}>
     */
    private function extractMetricSeries(array $runs): array
    {
        $series = [];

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

                if (! isset($series[$key])) {
                    $series[$key] = [
                        'values' => [],
                        'unit' => isset($entry['unit']) && is_string($entry['unit']) ? $entry['unit'] : '',
                        'higher_is_better' => isset($entry['higher_is_better']) && is_bool($entry['higher_is_better']) ? $entry['higher_is_better'] : false,
                        'metric_type' => isset($entry['metric_type']) && is_string($entry['metric_type']) ? $entry['metric_type'] : 'wall_clock',
                    ];
                }

                $series[$key]['values'][] = (float) $value;
            }
        }

        return $series;
    }
}
