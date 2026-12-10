<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Suites\OutboxSuite;
use App\Benchmarks\Suites\SuiteSupport;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;

test('aggregates per-run metrics into median, min, max, primary flag, and metadata', function (): void {
    $runs = [
        [
            'run' => 1,
            'metrics' => [
                'classic.consume_p10_msg_s' => SuiteSupport::metric(1000.0, 'msg/s', true, 'throughput', primary: true),
                'classic.worker_memory_mib' => SuiteSupport::metric(40.0, 'MiB', false, 'memory', primary: false),
            ],
        ],
        [
            'run' => 2,
            'metrics' => [
                'classic.consume_p10_msg_s' => SuiteSupport::metric(1200.0, 'msg/s', true, 'throughput', primary: true),
                'classic.worker_memory_mib' => SuiteSupport::metric(42.0, 'MiB', false, 'memory', primary: false),
            ],
        ],
        [
            'run' => 3,
            'metrics' => [
                'classic.consume_p10_msg_s' => SuiteSupport::metric(1100.0, 'msg/s', true, 'throughput', primary: true),
                'classic.worker_memory_mib' => SuiteSupport::metric(41.0, 'MiB', false, 'memory', primary: false),
            ],
        ],
    ];

    $summary = SuiteSupport::aggregateRunMetrics($runs);

    expect($summary['classic.consume_p10_msg_s']['median'])->toBe(1100.0);
    expect($summary['classic.consume_p10_msg_s']['min'])->toBe(1000.0);
    expect($summary['classic.consume_p10_msg_s']['max'])->toBe(1200.0);
    expect($summary['classic.consume_p10_msg_s']['unit'])->toBe('msg/s');
    expect($summary['classic.consume_p10_msg_s']['metric_type'])->toBe('throughput');
    expect($summary['classic.consume_p10_msg_s']['primary'])->toBeTrue();
    expect($summary['classic.worker_memory_mib']['primary'])->toBeFalse();
});

test('formats payload labels cleanly and detects host contention', function (): void {
    expect(SuiteSupport::formatPayloadLabel(100))->toBe('100B');
    expect(SuiteSupport::formatPayloadLabel(16384))->toBe('16KiB');
    expect(SuiteSupport::formatPayloadLabel(131072))->toBe('128KiB');

    $clean = SuiteSupport::evaluateHostCleanliness(16, [1.5, 1.4, 1.3], [2.0, 1.5, 1.4]);
    expect($clean['contended'])->toBeFalse();
    expect($clean['gate']->passed)->toBeTrue();

    $noisy = SuiteSupport::evaluateHostCleanliness(8, [1.0, 1.0, 1.0], [7.5, 4.0, 2.0]);
    expect($noisy['contended'])->toBeTrue();
    expect($noisy['gate']->passed)->toBeFalse();
});

test('merges production parity, driver context, and suite env overrides in precedence order', function (): void {
    $config = new RunConfig(
        suite: Suite::Throughput,
        driver: Driver::SnsSqs,
        cacheStore: 'database',
        redisClient: 'predis',
    );

    $env = SuiteSupport::subprocessEnv(
        $config,
        ['env' => ['AWS_ACCOUNT_ID' => '123456789012', 'SPOOLRAIL_RABBITMQ_PREFETCH' => '10']],
        ['SPOOLRAIL_RABBITMQ_PREFETCH' => '100'],
    );

    expect($env['APP_ENV'])->toBe('production');
    expect($env['APP_DEBUG'])->toBe('false');
    expect($env['CACHE_STORE'])->toBe('database');
    expect($env['REDIS_CLIENT'])->toBe('predis');
    expect($env['SPOOLRAIL_CONNECTION'])->toBe('snssqs');
    expect($env['AWS_ACCOUNT_ID'])->toBe('123456789012');
    expect($env['SPOOLRAIL_RABBITMQ_PREFETCH'])->toBe('100');
});

test('builds outbox suite config from benchmarks.outbox defaults and resolves OutboxSuite', function (): void {
    $built = SuiteSupport::buildRunConfig(
        configRepo: app(Repository::class),
        suiteRaw: 'outbox',
        driverRaw: 'rabbitmq',
        storeRaw: 'redis',
        quick: false,
        label: 'outbox-test',
        profile: true,
    );

    expect($built['config']->suite)->toBe(Suite::Outbox);
    expect($built['config']->driver)->toBe(Driver::RabbitMq);
    expect($built['config']->runs)->toBe(5);
    expect($built['config']->durationSeconds)->toBe(10);
    expect($built['config']->warmupSeconds)->toBe(2);
    expect($built['config']->payloadBytes)->toBe([100]);
    expect($built['config']->profile)->toBeTrue();
    expect($built['options']['outbox_concurrency'])->toBe(1);
    expect(SuiteSupport::makeSuite(app(Application::class), Suite::Outbox))->toBeInstanceOf(OutboxSuite::class);
});
