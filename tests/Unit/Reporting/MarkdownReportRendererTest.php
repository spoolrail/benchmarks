<?php

declare(strict_types=1);

use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Core\VerificationReport;
use App\Benchmarks\Reporting\MarkdownReportRenderer;
use App\Benchmarks\Stats\Verdict;
use App\Benchmarks\Stats\VerdictClassifier;

test('renders uniform multi-run report separating primary metrics from details and reflecting worker OPcache', function (): void {
    // --- Arrange ---
    $renderer = new MarkdownReportRenderer;
    $artifact = new RunArtifact(
        suite: Suite::Throughput,
        driver: Driver::RabbitMq,
        label: 'baseline',
        quick: false,
        startedAt: '2026-12-10T18:00:00Z',
        finishedAt: '2026-12-10T18:05:00Z',
        environment: [
            'spoolrail_git_sha' => 'abc123def456',
            'spoolrail_git_dirty' => false,
            'php_version' => '8.5.13',
            'opcache_enable_cli' => false,
            'opcache_jit' => 'disable',
            'cpu_cores' => 16,
            'load_average_pre' => [1.5, 1.4, 1.3],
            'load_average_post' => [1.8, 1.5, 1.3],
            'docker_images' => ['rmq' => ['tag' => 'rabbitmq:4.3.3-management', 'id' => 'sha256:1']],
        ],
        config: new RunConfig(Suite::Throughput, Driver::RabbitMq, label: 'baseline', opcacheCli: true, jit: 'disable'),
        runs: [['run' => 1], ['run' => 2], ['run' => 3], ['run' => 4], ['run' => 5]],
        summary: [
            'classic.consume_p10_msg_s' => ['median' => 1_934.0, 'min' => 1_890.0, 'max' => 1_972.0, 'unit' => 'msg/s', 'primary' => true],
            'classic.publish_latency_p50_ms' => ['median' => 0.474, 'min' => 0.460, 'max' => 0.490, 'unit' => 'ms', 'primary' => true],
            'classic.publish_latency_p95_ms' => ['median' => 0.812, 'min' => 0.780, 'max' => 0.850, 'unit' => 'ms', 'primary' => false],
            'classic.worker_memory_mib' => ['median' => 39.5, 'min' => 39.1, 'max' => 40.0, 'unit' => 'MiB', 'primary' => false],
        ],
        verification: new VerificationReport([
            VerificationGate::pass('work_count', 'ok'),
            VerificationGate::pass('handoff_locks', 'ok'),
        ]),
        limiterProfile: [
            'cpu_shares' => [
                'actors' => [
                    'php_consumer' => ['cpu_seconds' => 2.4, 'share_percent' => 57.0],
                    'rabbitmq1' => ['cpu_seconds' => 1.0, 'share_percent' => 24.0],
                ],
            ],
            'redis_commandstats' => ['total_calls' => 25_000, 'total_usec' => 84_500],
        ],
        scopeStatement: 'Local 3-node RabbitMQ (classic and quorum queues) with small 100-byte JSON messages and Redis locks.',
    );

    // --- Act ---
    $markdown = $renderer->renderRun($artifact);
    $terminal = $renderer->renderTerminalRun($artifact);

    // --- Assert ---
    expect($markdown)->toContain('# Throughput (RabbitMQ) - baseline');
    expect($markdown)->toContain('> Local 3-node RabbitMQ (classic and quorum queues) with small 100-byte JSON messages and Redis locks (5 runs).');
    expect($markdown)->toContain('| Metric | Median | Range |');
    expect($markdown)->toContain('| Consume throughput, prefetch 10 (classic) | 1,934 msg/s | 1,890 to 1,972 |');
    expect($markdown)->toContain('| Publish latency, median (classic) | 0.474 ms | 0.460 to 0.490 |');
    expect($markdown)->toContain('**Limiter:** CPU php consumer 57%, rabbitmq1 24%, Redis 25,000 commands (84.5 ms server CPU).');
    expect($markdown)->toContain('**Checks:** Passed (2/2).');
    expect($markdown)->toContain('<details>');
    expect($markdown)->toContain('<summary>Details</summary>');
    expect($markdown)->toContain('| Publish latency, 95th percentile (classic) | 0.812 ms | 0.780 to 0.850 |');
    expect($markdown)->toContain('- **Spoolrail:** `abc123def456`');
    expect($markdown)->toContain('- **PHP:** 8.5.13 (OPcache CLI on, JIT disable)');

    expect($terminal)->toContain('| Consume throughput, prefetch 10 (classic) |');
    expect($terminal)->not->toContain('Publish latency, 95th percentile (classic)');
    expect($terminal)->not->toContain('<details>');
});

test('renders single-value table, normalized units, and clean check failures on quick emulator runs', function (): void {
    // --- Arrange ---
    $renderer = new MarkdownReportRenderer;
    $artifact = new RunArtifact(
        suite: Suite::Throughput,
        driver: Driver::SnsSqs,
        label: null,
        quick: true,
        startedAt: '2026-12-10T18:00:00Z',
        finishedAt: '2026-12-10T18:05:00Z',
        environment: ['php_version' => '8.5.13'],
        config: new RunConfig(Suite::Throughput, Driver::SnsSqs, runs: 1, quick: true),
        runs: [['run' => 1]],
        summary: [
            'consume_php_cpu_us_per_msg' => ['median' => 664.2, 'min' => 664.2, 'max' => 664.2, 'unit' => 'us/msg', 'primary' => true],
            'http_calls_per_1k' => ['median' => 1_000.0, 'min' => 1_000.0, 'max' => 1_000.0, 'unit' => 'calls/1k', 'primary' => true],
        ],
        verification: new VerificationReport([
            VerificationGate::pass('run1.100B.work_count', 'ok'),
            VerificationGate::fail('run1.100B.handoff_locks', 'Missing 2 completion locks'),
            VerificationGate::fail('run1.100B.worker_alive', ''),
        ]),
        scopeStatement: 'Local MiniStack emulator with small 100-byte JSON messages and Redis locks. Measures PHP and AWS SDK client overhead only (no cloud network latency, TLS, IAM, disk persistence, or throttling).',
    );

    // --- Act ---
    $markdown = $renderer->renderRun($artifact);

    // --- Assert ---
    expect($markdown)->toContain('# Throughput (AWS (SNS/SQS))');
    expect($markdown)->toContain('> Local MiniStack emulator with small 100-byte JSON messages and Redis locks. Measures PHP and AWS SDK client overhead only (no cloud network latency, TLS, IAM, disk persistence, or throttling) (1-run quick check).');
    expect($markdown)->toContain('| Metric | Value |');
    expect($markdown)->toContain('| Consumer PHP CPU per message | 664.2 µs/msg |');
    expect($markdown)->toContain('| HTTP requests per 1,000 messages | 1,000 requests/1k |');
    expect($markdown)->toContain('**Checks:** Failed: Missing 2 completion locks, worker alive.');
    expect($markdown)->not->toContain('run1.100B.');
});

test('renders comparison report with bold verdict lead line, plain-English labels, and secondary metrics in details', function (): void {
    // --- Arrange ---
    $renderer = new MarkdownReportRenderer;
    $classifier = new VerdictClassifier;

    $primaryMetric = $classifier->classify(
        metric: 'classic.consume_p10_msg_s',
        unit: 'msg/s',
        higherIsBetter: true,
        baseValues: [1_000.0, 1_010.0, 1_020.0, 1_030.0, 1_040.0],
        candidateValues: [1_400.0, 1_410.0, 1_420.0, 1_430.0, 1_440.0],
        metricType: 'throughput',
    );
    $secondaryMetric = $classifier->classify(
        metric: 'classic.worker_memory_mib',
        unit: 'MiB',
        higherIsBetter: false,
        baseValues: [40.0, 40.1, 40.2, 40.3, 40.4],
        candidateValues: [40.0, 40.1, 40.2, 40.3, 40.4],
        metricType: 'memory',
    );

    $comparison = new ComparisonArtifact(
        suite: Suite::Throughput,
        driver: Driver::RabbitMq,
        baseRef: 'main',
        candidateRef: 'working-tree',
        interleavedOrder: ['base', 'candidate', 'base', 'candidate', 'base', 'candidate', 'base', 'candidate', 'base', 'candidate'],
        runsPerSide: 5,
        environment: ['php_version' => '8.5.13'],
        config: new RunConfig(Suite::Throughput, Driver::RabbitMq),
        baseRuns: [[
            'metrics' => [
                'classic.consume_p10_msg_s' => ['primary' => true],
                'classic.worker_memory_mib' => ['primary' => false],
            ],
        ]],
        candidateRuns: [],
        metrics: [$primaryMetric, $secondaryMetric],
        verdict: Verdict::Faster,
        inconclusiveReasons: [],
        limiterSummary: 'bound by Redis client RTT',
        scopeStatement: 'Local 3-node RabbitMQ with small 100-byte JSON messages and Redis locks.',
    );

    // --- Act ---
    $markdown = $renderer->renderComparison($comparison);
    $terminal = $renderer->renderTerminalComparison($comparison);

    // --- Assert ---
    expect($markdown)->toContain('# Throughput Comparison (RabbitMQ): main -> working-tree');
    expect($markdown)->toContain('**Faster: Consume throughput, prefetch 10 (classic) 1,020 -> 1,420 msg/s (+400.0 msg/s, +39.2%), median of 5 interleaved runs per side');
    expect($markdown)->toContain('| Metric | Base | Candidate | Delta | p-value | Verdict |');
    expect($markdown)->toContain('| Consume throughput, prefetch 10 (classic) | 1,020 msg/s | 1,420 msg/s | +400.0 (+39.2%) | 0.0079 | Faster |');
    expect($markdown)->toContain('**Limiter:** bound by Redis client RTT.');
    expect($markdown)->toContain('**Checks:** Passed (5 interleaved runs per side).');
    expect($markdown)->toContain('<summary>Details</summary>');
    expect($markdown)->toContain('| Worker memory (classic) |');

    expect($terminal)->toContain('Consume throughput, prefetch 10 (classic)');
    expect($terminal)->not->toContain('Worker memory (classic)');
    expect($terminal)->not->toContain('<details>');
});

test('formats MySQL outbox durability and EXPLAIN details alongside CPU shares in limiter summary', function (): void {
    // --- Arrange ---
    $renderer = new MarkdownReportRenderer;
    $profile = [
        'cpu_shares' => [
            'actors' => [
                'php_outbox_worker' => ['cpu_seconds' => 1.8, 'share_percent' => 45.0],
                'mysql' => ['cpu_seconds' => 1.4, 'share_percent' => 35.0],
                'rabbitmq1' => ['cpu_seconds' => 0.8, 'share_percent' => 20.0],
            ],
        ],
        'mysql' => [
            'mysql_variables' => [
                'version' => '8.4.5',
                'innodb_flush_log_at_trx_commit' => '1',
                'sync_binlog' => '1',
            ],
            'explains' => [
                ['id' => 1, 'table' => 'outbox_publications', 'type' => 'range'],
            ],
        ],
    ];

    // --- Act ---
    $summary = $renderer->formatLimiterSummary($profile);

    // --- Assert ---
    expect($summary)->toBe('CPU php outbox worker 45%, mysql 35%, rabbitmq1 20%, MySQL (innodb_flush=1, sync_binlog=1, 1 EXPLAIN plan).');
});
