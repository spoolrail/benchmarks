<?php

declare(strict_types=1);

use App\Benchmarks\Environment\EnvironmentInspector;

test('detects host contention on high pre/post load or mid-run spike', function (): void {
    // --- Act ---
    $clean = EnvironmentInspector::detectHostContention(16, [1.8, 1.9, 2.0], [2.4, 2.0, 2.0]);
    $highPre = EnvironmentInspector::detectHostContention(8, [6.2, 5.0, 4.5], [5.8, 5.1, 4.6]);
    $spike = EnvironmentInspector::detectHostContention(8, [1.0, 1.0, 1.0], [5.5, 2.5, 1.5]);

    // --- Assert ---
    expect($clean['contended'])->toBeFalse();
    expect($clean['reasons'])->toBe([]);

    expect($highPre['contended'])->toBeTrue();
    expect($highPre['reasons'][0])->toContain('pre-run 1m load average');

    expect($spike['contended'])->toBeTrue();
    expect($spike['reasons'][0])->toContain('spiked');
});

test('builds production parity CLI flags, env overrides, and audits runtime issues', function (): void {
    // --- Act ---
    $flags = EnvironmentInspector::phpCliFlags(opcacheCli: true, jit: 'tracing');
    $env = EnvironmentInspector::environmentOverrides(redisClient: 'phpredis', cacheStore: 'redis');
    $issues = EnvironmentInspector::auditRuntime(
        opcacheCli: false,
        appEnv: 'local',
        appDebug: true,
        loadedExtensions: ['Core', 'Xdebug', 'redis'],
        redisClient: 'predis',
    );
    $cleanIssues = EnvironmentInspector::auditRuntime(
        opcacheCli: true,
        appEnv: 'production',
        appDebug: false,
        loadedExtensions: ['Core', 'redis'],
        redisClient: 'phpredis',
    );

    // --- Assert ---
    expect($flags)->toBe([
        '-d', 'opcache.enable_cli=1',
        '-d', 'opcache.jit=tracing',
        '-d', 'opcache.jit_buffer_size=64M',
    ]);
    expect($env)->toBe([
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'REDIS_CLIENT' => 'phpredis',
        'CACHE_STORE' => 'redis',
    ]);
    expect($issues)->toHaveCount(5);
    expect($cleanIssues)->toBe([]);
});

test('profiles Redis commandstats deltas and CPU shares', function (): void {
    // --- Arrange ---
    $beforeRedis = EnvironmentInspector::parseRedisCommandStats(<<<'INFO'
    cmdstat_set:calls=100,usec=500,usec_per_call=5.00
    cmdstat_rpush:calls=50,usec=250,usec_per_call=5.00
    INFO);

    $afterRedis = EnvironmentInspector::parseRedisCommandStats(<<<'INFO'
    cmdstat_set:calls=1100,usec=4500,usec_per_call=4.09
    cmdstat_rpush:calls=1050,usec=3250,usec_per_call=3.10
    INFO);

    // --- Act ---
    $redisDelta = EnvironmentInspector::diffRedisCommandStats($beforeRedis, $afterRedis);
    $profile = EnvironmentInspector::buildLimiterProfile(
        cpuSecondsByActor: ['php-worker' => 12.0, 'rabbitmq' => 4.0, 'redis' => 4.0],
        redisDelta: $redisDelta,
    );

    // --- Assert ---
    expect($redisDelta['total_calls'])->toBe(2_000);
    expect($redisDelta['commands']['set']['calls'])->toBe(1_000);
    expect($redisDelta['commands']['set']['usec_per_call'])->toBe(4.0);
    expect($profile['summary'])->toContain('php-worker (60.0%');
});
