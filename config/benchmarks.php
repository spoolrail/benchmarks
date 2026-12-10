<?php

declare(strict_types=1);

return [
    'runs' => 5,

    'throughput' => [
        'duration_seconds' => 10,
        'warmup_seconds' => 2,
        'payload_bytes' => [100],
        'prefetch' => [10, 100],
        'queue_types' => ['classic', 'quorum'],
    ],

    'runtime' => [
        'subscriptions' => 14,
        'active_subscriptions' => 7,
        'processes' => 3,
        'prefetch' => 10,
        'messages_per_subscription' => 100,
        'handoff_delay_microseconds' => 0,
    ],

    'resources' => [
        'subscriptions' => [1, 5, 10, 25],
        'processes' => 3,
        'prefetch' => 10,
        'soak_seconds' => 10,
    ],

    'outbox' => [
        'duration_seconds' => 10,
        'warmup_seconds' => 2,
        'payload_bytes' => [100],
        'concurrency' => 1,
    ],

    'consumer_subscriptions' => max(
        1,
        (int) env('SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS', 1),
    ),
    'active_consumer_subscriptions' => max(
        0,
        (int) env(
            'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS',
            env('SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS', 1),
        ),
    ),
    'capture_handoffs' => filter_var(
        env('BENCHMARK_CAPTURE_HANDOFFS', env('SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS', false)),
        FILTER_VALIDATE_BOOL,
    ),
    'handoff_delay_microseconds' => max(
        0,
        (int) env('BENCHMARK_HANDOFF_DELAY_US', env('SPOOLRAIL_BENCHMARK_HANDOFF_DELAY_MICROSECONDS', 0)),
    ),
];
