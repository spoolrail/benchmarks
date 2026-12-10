<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;

test('round-trips RunArtifact slot payloads for isolated comparison subprocesses', function (): void {
    // --- Arrange ---
    $config = new RunConfig(
        suite: Suite::Throughput,
        driver: Driver::RabbitMq,
        runs: 1,
        quick: true,
        label: 'slot',
    );
    $verification = new VerificationReport([
        VerificationGate::pass('backlog_non_starved', '12,000 remaining'),
        VerificationGate::fail('advisory', 'note', fatal: false),
    ]);
    $artifact = new RunArtifact(
        suite: Suite::Throughput,
        driver: Driver::RabbitMq,
        label: 'slot',
        quick: true,
        startedAt: '2026-12-10T18:00:00Z',
        finishedAt: '2026-12-10T18:01:00Z',
        environment: ['php_version' => '8.5.13', 'cpu_cores' => 16],
        config: $config,
        runs: [['run' => 1, 'metrics' => ['classic.consume_p10_msg_s' => ['value' => 1_900.0]]]],
        summary: ['classic.consume_p10_msg_s' => ['median' => 1_900.0, 'min' => 1_900.0, 'max' => 1_900.0]],
        verification: $verification,
        limiterProfile: ['summary' => 'CPU php consumer 60%.'],
        scopeStatement: 'Local 3-node RabbitMQ with 100-byte JSON messages.',
        notes: ['Clean host'],
    );

    // --- Act ---
    $hydrated = RunArtifact::fromSlotArray($artifact->toSlotArray(), $config);
    $queueState = new QueueState(450, 0, 1.25);

    // --- Assert ---
    expect($hydrated->runs)->toBe($artifact->runs);
    expect($hydrated->summary)->toBe($artifact->summary);
    expect($hydrated->verification->passed())->toBeTrue();
    expect($hydrated->verification->allPassed())->toBeFalse();
    expect($hydrated->limiterProfile)->toBe($artifact->limiterProfile);
    expect($hydrated->scopeStatement)->toBe($artifact->scopeStatement);
    expect($queueState->ready)->toBe(450);
    expect($queueState->unacknowledged)->toBe(0);
    expect($queueState->containerCpuSeconds)->toBe(1.25);
});

test('marks VerificationReport failed when any fatal gate fails', function (): void {
    $report = new VerificationReport([
        VerificationGate::pass('process_alive'),
        VerificationGate::fail('handoff_locks', 'expected 1000 completed locks, found 998'),
    ]);

    expect($report->passed())->toBeFalse();
    expect($report->failureReasons())->toBe(['handoff_locks: expected 1000 completed locks, found 998']);
});
