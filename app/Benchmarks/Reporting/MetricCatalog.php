<?php

declare(strict_types=1);

namespace App\Benchmarks\Reporting;

final class MetricCatalog
{
    /**
     * @var array<string, string>
     */
    private const array EXACT_LABELS = [
        'consume_php_cpu_us_per_msg' => 'Consumer PHP CPU per message',
        'consume_http_calls_per_1k' => 'Consumer HTTP requests per 1,000 messages',
        'publish_php_cpu_us_per_msg' => 'Publisher PHP CPU per message',
        'publish_http_calls_per_1k' => 'Publisher HTTP requests per 1,000 messages',
        'http_calls_per_1k' => 'HTTP requests per 1,000 messages',
        'worker_memory_mib' => 'Worker memory',
        'handoffs_per_second' => 'Handoff throughput',
        'lane_interval_p95_ms' => 'Per-subscription wait, 95th percentile',
        'lane_interval_worst_ms' => 'Per-subscription wait, worst',
        'shutdown_seconds' => 'Graceful shutdown time',
        'tree_memory_mib' => 'Process-tree memory',
        'spoolrail_overhead_mib' => 'Spoolrail + driver overhead',
        'stage.bare_php_mib' => 'Bare PHP',
        'stage.laravel_bootstrap_mib' => 'Laravel bootstrap',
        'stage.idle_artisan_mib' => 'Idle Artisan',
        'stage.resolved_consumer_deps_mib' => 'Resolved consumer deps',
        'stage.spoolrail_orchestrator_mib' => 'Spoolrail orchestrator',
        'stage.connected_worker_mib' => 'Connected worker',
        'stage.worker_after_first_handoff_mib' => 'Worker after first handoff',
        'outbox_staging_msg_s' => 'Outbox staging throughput',
        'outbox_drain_msg_s' => 'Outbox drain throughput',
        'outbox_drain_php_cpu_us_per_msg' => 'Outbox drain PHP CPU per message',
        'outbox_worker_memory_mib' => 'Outbox worker memory',
        'outbox_staging_latency_p50_ms' => 'Outbox staging latency, median',
        'outbox_staging_latency_p95_ms' => 'Outbox staging latency, 95th percentile',
    ];

    public static function label(string $key): string
    {
        if (isset(self::EXACT_LABELS[$key])) {
            return self::EXACT_LABELS[$key];
        }

        // RabbitMQ throughput: {queueType}.{payload}.{metric} or {queueType}.{metric}
        if (preg_match('/^(classic|quorum)\.(?:(\d+(?:B|KiB|MiB))\.)?(.+)$/', $key, $matches) === 1) {
            return self::formatThroughputMetric($matches[3], $matches[1], $matches[2] !== '' ? $matches[2] : null);
        }

        // Emulator throughput with optional payload prefix: {payload}.{metric}
        if (preg_match('/^(\d+(?:B|KiB|MiB))\.(.+)$/', $key, $matches) === 1) {
            return self::formatThroughputMetric($matches[2], null, $matches[1]);
        }

        // Resources per subscription count: subs_{N}.{metric}
        if (preg_match('/^subs_(\d+)\.(.+)$/', $key, $matches) === 1) {
            $count = (int) $matches[1];
            $subLabel = $count === 1 ? '1 subscription' : "{$count} subscriptions";

            $base = match ($matches[2]) {
                'startup_seconds' => 'Startup time',
                'idle_memory_mib' => 'Idle memory',
                'idle_cpu_percent' => 'Idle CPU',
                default => self::humanizeFallback($matches[2]),
            };

            return "{$base} ({$subLabel})";
        }

        if (str_contains($key, ' ') && ! str_contains($key, '_')) {
            return $key;
        }

        return self::humanizeFallback($key);
    }

    public static function unit(string $key): string
    {
        return match (true) {
            str_ends_with($key, '_msg_s') => 'msg/s',
            $key === 'handoffs_per_second' => 'handoffs/s',
            str_ends_with($key, '_us_per_msg') => 'µs/msg',
            str_ends_with($key, '_per_1k') => 'requests/1k',
            str_ends_with($key, '_mib') => 'MiB',
            str_ends_with($key, '_ms') => 'ms',
            str_ends_with($key, '_percent') => '%',
            str_ends_with($key, '_seconds') => 's',
            default => '',
        };
    }

    public static function displayUnit(string $unit): string
    {
        return match ($unit) {
            'us/msg' => 'µs/msg',
            'calls/1k', 'RPCs/1k' => 'requests/1k',
            default => $unit,
        };
    }

    private static function formatThroughputMetric(string $metric, ?string $queueType, ?string $payload): string
    {
        $qualifiers = [];

        if ($queueType !== null) {
            $qualifiers[] = $queueType;
        }

        if ($payload !== null && $payload !== '100B') {
            $qualifiers[] = self::formatPayload($payload);
        }

        if (preg_match('/^consume_p(\d+)_msg_s$/', $metric, $matches) === 1) {
            return self::withQualifiers('Consume throughput, prefetch '.$matches[1], $qualifiers);
        }

        $base = match ($metric) {
            'publish_latency_p50_ms' => 'Publish latency, median',
            'publish_latency_p95_ms' => 'Publish latency, 95th percentile',
            'publish_throughput_msg_s' => 'Publish throughput',
            'consume_php_cpu_us_per_msg' => 'Consumer PHP CPU per message',
            'consume_http_calls_per_1k' => 'Consumer HTTP requests per 1,000 messages',
            'publish_php_cpu_us_per_msg' => 'Publisher PHP CPU per message',
            'publish_http_calls_per_1k' => 'Publisher HTTP requests per 1,000 messages',
            'http_calls_per_1k' => 'HTTP requests per 1,000 messages',
            'worker_memory_mib' => 'Worker memory',
            default => self::humanizeFallback($metric),
        };

        return self::withQualifiers($base, $qualifiers);
    }

    private static function formatPayload(string $payload): string
    {
        if (preg_match('/^(\d+)(KiB|MiB)$/', $payload, $matches) === 1) {
            return "{$matches[1]} {$matches[2]}";
        }

        if (preg_match('/^(\d+)B$/', $payload, $matches) === 1) {
            return "{$matches[1]}-byte";
        }

        return $payload;
    }

    /**
     * @param  list<string>  $qualifiers
     */
    private static function withQualifiers(string $base, array $qualifiers): string
    {
        if ($qualifiers === []) {
            return $base;
        }

        return sprintf('%s (%s)', $base, implode(', ', $qualifiers));
    }

    private static function humanizeFallback(string $key): string
    {
        $words = preg_replace('/[._]+/', ' ', trim($key)) ?? $key;
        $words = preg_replace('/\bphp\b/i', 'PHP', $words) ?? $words;
        $words = preg_replace('/\bcpu\b/i', 'CPU', $words) ?? $words;
        $words = preg_replace('/\bhttp\b/i', 'HTTP', $words) ?? $words;
        $words = preg_replace('/\bmib\b/i', 'MiB', $words) ?? $words;

        return ucfirst($words);
    }
}
