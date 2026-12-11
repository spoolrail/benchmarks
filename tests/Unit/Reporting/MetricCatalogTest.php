<?php

declare(strict_types=1);

use App\Benchmarks\Reporting\MetricCatalog;

test('formats consolidated suite metric keys into plain-English labels and units', function (string $key, string $expectedLabel, string $expectedUnit): void {
    expect(MetricCatalog::label($key))->toBe($expectedLabel);
    expect(MetricCatalog::unit($key))->toBe($expectedUnit);
})->with([
    'rabbitmq publish latency median' => ['classic.publish_latency_p50_ms', 'Publish latency, median (classic)', 'ms'],
    'rabbitmq publish latency 95th percentile' => ['quorum.publish_latency_p95_ms', 'Publish latency, 95th percentile (quorum)', 'ms'],
    'rabbitmq publish throughput' => ['classic.publish_throughput_msg_s', 'Publish throughput (classic)', 'msg/s'],
    'rabbitmq consume prefetch 10' => ['classic.consume_p10_msg_s', 'Consume throughput, prefetch 10 (classic)', 'msg/s'],
    'rabbitmq consume 16 KiB prefetch 100' => ['quorum.16KiB.consume_p100_msg_s', 'Consume throughput, prefetch 100 (quorum, 16 KiB)', 'msg/s'],
    'rabbitmq worker memory' => ['classic.worker_memory_mib', 'Worker memory (classic)', 'MiB'],
    'emulator consume cpu' => ['consume_php_cpu_us_per_msg', 'Consumer PHP CPU per message', 'µs/msg'],
    'emulator consume http requests' => ['consume_http_calls_per_1k', 'Consumer HTTP requests per 1,000 messages', 'requests/1k'],
    'emulator publish cpu' => ['publish_php_cpu_us_per_msg', 'Publisher PHP CPU per message', 'µs/msg'],
    'emulator publish http requests' => ['publish_http_calls_per_1k', 'Publisher HTTP requests per 1,000 messages', 'requests/1k'],
    'emulator http requests' => ['http_calls_per_1k', 'HTTP requests per 1,000 messages', 'requests/1k'],
    'emulator worker memory' => ['worker_memory_mib', 'Worker memory', 'MiB'],
    'runtime handoff throughput' => ['handoffs_per_second', 'Handoff throughput', 'handoffs/s'],
    'runtime per-subscription wait p95' => ['lane_interval_p95_ms', 'Per-subscription wait, 95th percentile', 'ms'],
    'runtime per-subscription wait worst' => ['lane_interval_worst_ms', 'Per-subscription wait, worst', 'ms'],
    'runtime graceful shutdown' => ['shutdown_seconds', 'Graceful shutdown time', 's'],
    'runtime tree memory' => ['tree_memory_mib', 'Process-tree memory', 'MiB'],
    'resources startup 1 subscription' => ['subs_1.startup_seconds', 'Startup time (1 subscription)', 's'],
    'resources idle memory 25 subscriptions' => ['subs_25.idle_memory_mib', 'Idle memory (25 subscriptions)', 'MiB'],
    'resources idle cpu 10 subscriptions' => ['subs_10.idle_cpu_percent', 'Idle CPU (10 subscriptions)', '%'],
    'memory spoolrail overhead' => ['spoolrail_overhead_mib', 'Spoolrail + driver overhead', 'MiB'],
    'memory stage bare php' => ['stage.bare_php_mib', 'Bare PHP', 'MiB'],
    'memory stage worker after handoff' => ['stage.worker_after_first_handoff_mib', 'Worker after first handoff', 'MiB'],
    'outbox staging throughput' => ['outbox_staging_msg_s', 'Outbox staging throughput', 'msg/s'],
    'outbox drain throughput' => ['outbox_drain_msg_s', 'Outbox drain throughput', 'msg/s'],
    'outbox drain cpu' => ['outbox_drain_php_cpu_us_per_msg', 'Outbox drain PHP CPU per message', 'µs/msg'],
    'outbox worker memory' => ['outbox_worker_memory_mib', 'Outbox worker memory', 'MiB'],
    'outbox staging latency median' => ['outbox_staging_latency_p50_ms', 'Outbox staging latency, median', 'ms'],
    'outbox staging latency 95th percentile' => ['outbox_staging_latency_p95_ms', 'Outbox staging latency, 95th percentile', 'ms'],
]);
