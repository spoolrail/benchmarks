<?php

declare(strict_types=1);

use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Reporting\ReportWriter;
use App\Benchmarks\Stats\Verdict;
use Carbon\CarbonImmutable;

test('writes Markdown-only single-run and comparison reports with canonical filenames', function (): void {
    // --- Arrange ---
    $tempDir = sys_get_temp_dir().'/spoolrail-bench-writer-'.bin2hex(random_bytes(6));
    $writer = new ReportWriter($tempDir);
    $timestamp = CarbonImmutable::parse('2026-12-10T18:05:00Z');

    $runArtifact = new RunArtifact(
        suite: Suite::Throughput,
        driver: Driver::RabbitMq,
        label: 'PR 30 Baseline!',
        quick: false,
        startedAt: '2026-12-10T18:00:00Z',
        finishedAt: '2026-12-10T18:05:00Z',
        environment: [],
        config: new RunConfig(Suite::Throughput, Driver::RabbitMq, label: 'PR 30 Baseline!'),
        runs: [['run' => 1]],
        summary: [],
        verification: new VerificationReport([VerificationGate::pass('ok')]),
    );
    $comparisonArtifact = new ComparisonArtifact(
        suite: Suite::Memory,
        driver: Driver::PubSub,
        baseRef: 'main',
        candidateRef: 'working-tree',
        interleavedOrder: ['base', 'candidate'],
        runsPerSide: 5,
        environment: [],
        config: new RunConfig(Suite::Memory, Driver::PubSub),
        baseRuns: [],
        candidateRuns: [],
        metrics: [],
        verdict: Verdict::NoMeasurableDifference,
    );

    try {
        // --- Act ---
        $runPath = $writer->writeRun($runArtifact, "# Run Report\n", $timestamp);
        $comparePath = $writer->writeComparison($comparisonArtifact, "# Compare Report\n", 'local-check', $timestamp);
        $writtenFiles = array_map('basename', glob($tempDir.'/*') ?: []);

        // --- Assert ---
        expect(basename($runPath))->toBe('20261210-180500-throughput-rabbitmq-pr-30-baseline.md');
        expect(basename($comparePath))->toBe('20261210-180500-compare-memory-pubsub-local-check.md');
        expect(file_get_contents($runPath))->toBe("# Run Report\n");
        expect(file_get_contents($comparePath))->toBe("# Compare Report\n");
        expect($writtenFiles)->toHaveCount(2);
    } finally {
        array_map('unlink', glob($tempDir.'/*') ?: []);
        if (is_dir($tempDir)) {
            rmdir($tempDir);
        }
    }
});
