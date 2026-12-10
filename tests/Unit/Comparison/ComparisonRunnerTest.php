<?php

declare(strict_types=1);

use App\Benchmarks\Comparison\ComparisonRunner;
use App\Benchmarks\Comparison\SpoolrailSnapshotter;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Stats\Verdict;
use Illuminate\Contracts\Foundation\Application;

function makeFakeRunArtifact(
    RunConfig $config,
    array $metrics,
    ?VerificationReport $verification = null,
    bool $emulatorBound = false,
    bool $hostContended = false,
): RunArtifact {
    return new RunArtifact(
        suite: $config->suite,
        driver: $config->driver,
        label: $config->label,
        quick: false,
        startedAt: '2026-12-10T20:00:00+00:00',
        finishedAt: '2026-12-10T20:00:15+00:00',
        environment: ['php_version' => PHP_VERSION],
        config: $config,
        runs: [[
            'run' => 1,
            'driver' => $config->driver->value,
            'metrics' => $metrics,
            'verification_passed' => ($verification ?? new VerificationReport([VerificationGate::pass('ok')]))->passed(),
            'emulator_bound' => $emulatorBound,
            'host_contended' => $hostContended,
        ]],
        summary: [],
        verification: $verification ?? new VerificationReport([VerificationGate::pass('ok')]),
        scopeStatement: 'Local 3-node RabbitMQ (classic queue) with small 100-byte JSON messages and Redis locks.',
    );
}

function makeStubSnapshotter(array &$events, ?string &$activeSide = null): SpoolrailSnapshotter
{
    return new class($events, $activeSide) extends SpoolrailSnapshotter
    {
        /** @var array<int, string> */
        private array $events;

        private ?string $activeSide;

        /** @param array<int, string> $events */
        public function __construct(array &$events, ?string &$activeSide)
        {
            parent::__construct();
            $this->events = &$events;
            $this->activeSide = &$activeSide;
        }

        public function prepare(string $baseRefOrPath, string $candidateRefOrPath): array
        {
            $this->events[] = 'prepare';

            return [
                'base_ref' => $baseRefOrPath,
                'candidate_ref' => $candidateRefOrPath,
            ];
        }

        public function activate(string $side): void
        {
            $this->activeSide = $side;
            $this->events[] = "activate:{$side}";
        }

        public function restore(): void
        {
            $this->events[] = 'restore';
        }
    };
}

function makeCleanInspector(): EnvironmentInspector
{
    return new class extends EnvironmentInspector
    {
        public function cpuCores(): int
        {
            return 16;
        }

        public function loadAverage(): ?array
        {
            return [1.0, 1.0, 1.0];
        }
    };
}

test('rejects fewer than 5 interleaved runs per side and rejects quick mode', function (): void {
    $events = [];
    $runner = new ComparisonRunner(
        app: app(Application::class),
        snapshotter: makeStubSnapshotter($events),
        environmentInspector: makeCleanInspector(),
        slotRunner: static fn (): RunArtifact => throw new RuntimeException('Should not execute.'),
    );

    expect(fn () => $runner->run(
        new RunConfig(suite: Suite::Throughput, driver: Driver::RabbitMq, runs: 4),
        'main',
        'HEAD',
    ))->toThrow(InvalidArgumentException::class, 'at least 5 runs per side');

    expect(fn () => $runner->run(
        new RunConfig(suite: Suite::Throughput, driver: Driver::RabbitMq, runs: 5, quick: true),
        'main',
        'HEAD',
    ))->toThrow(InvalidArgumentException::class, '--quick is not allowed');
});

test('executes strictly interleaved A, B, A, B runs, classifies faster verdict, and always restores snapshots', function (): void {
    $events = [];
    $activeSide = null;
    $baseValues = [1000.0, 1010.0, 1005.0, 995.0, 1008.0];
    $candidateValues = [1420.0, 1440.0, 1435.0, 1410.0, 1450.0];
    $baseIdx = 0;
    $candidateIdx = 0;

    $runner = new ComparisonRunner(
        app: app(Application::class),
        snapshotter: makeStubSnapshotter($events, $activeSide),
        environmentInspector: makeCleanInspector(),
        slotRunner: static function (RunConfig $config) use (&$activeSide, $baseValues, $candidateValues, &$baseIdx, &$candidateIdx): RunArtifact {
            $val = $activeSide === 'base'
                ? $baseValues[$baseIdx++]
                : $candidateValues[$candidateIdx++];

            return makeFakeRunArtifact($config, [
                'classic.consume_p10_msg_s' => [
                    'value' => $val,
                    'unit' => 'msg/s',
                    'higher_is_better' => true,
                    'metric_type' => 'throughput',
                    'primary' => true,
                ],
            ]);
        },
    );

    $artifact = $runner->run(
        new RunConfig(suite: Suite::Throughput, driver: Driver::RabbitMq, runs: 5),
        'main',
        'feature',
    );

    expect($artifact->interleavedOrder)->toBe([
        'base', 'candidate', 'base', 'candidate', 'base',
        'candidate', 'base', 'candidate', 'base', 'candidate',
    ]);
    expect($events)->toBe([
        'prepare',
        'activate:base', 'activate:candidate',
        'activate:base', 'activate:candidate',
        'activate:base', 'activate:candidate',
        'activate:base', 'activate:candidate',
        'activate:base', 'activate:candidate',
        'restore',
    ]);
    expect($artifact->verdict)->toBe(Verdict::Faster);
    expect($artifact->metrics)->toHaveCount(1);
    expect($artifact->metrics[0]->pValue)->toBeLessThan(0.05);
    expect($artifact->metrics[0]->rangesOverlap)->toBeFalse();
});

test('propagates verification failure and emulator-bound flags into inconclusive verdict', function (): void {
    $events = [];
    $call = 0;

    $runner = new ComparisonRunner(
        app: app(Application::class),
        snapshotter: makeStubSnapshotter($events),
        environmentInspector: makeCleanInspector(),
        slotRunner: static function (RunConfig $config) use (&$call): RunArtifact {
            $call++;
            $isBase = $call % 2 === 1;

            return makeFakeRunArtifact(
                $config,
                [
                    'wall_throughput' => [
                        'value' => $isBase ? 500.0 : 900.0,
                        'unit' => 'msg/s',
                        'higher_is_better' => true,
                        'metric_type' => 'throughput',
                        'primary' => true,
                    ],
                    'consume_php_cpu_us_per_msg' => [
                        'value' => $isBase ? 200.0 : 120.0,
                        'unit' => 'µs/msg',
                        'higher_is_better' => false,
                        'metric_type' => 'cpu_time',
                        'primary' => true,
                    ],
                ],
                verification: $call === 4
                    ? new VerificationReport([VerificationGate::fail('handoff_locks', 'Missing 2 lock keys')])
                    : new VerificationReport([VerificationGate::pass('handoff_locks')]),
                emulatorBound: true,
            );
        },
    );

    $artifact = $runner->run(
        new RunConfig(suite: Suite::Throughput, driver: Driver::SnsSqs, runs: 5),
        'main',
        'feature',
    );

    expect($artifact->verdict)->toBe(Verdict::Inconclusive);
    expect(implode(' ', $artifact->inconclusiveReasons))->toContain('emulator-bound (wall-clock inconclusive)');
    expect(implode(' ', $artifact->inconclusiveReasons))->toContain('Missing 2 lock keys');
    expect(end($events))->toBe('restore');
});
