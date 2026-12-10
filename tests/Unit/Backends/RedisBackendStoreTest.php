<?php

declare(strict_types=1);

use App\Benchmarks\Backends\RedisBackendStore;
use Illuminate\Config\Repository;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;

test('scans and verifies handoff locks safely using phpredis scan retry option', function (): void {
    // --- Arrange ---
    $rawClient = Mockery::mock(Redis::class);
    $rawClient->shouldReceive('getOption')->with(Redis::OPT_PREFIX)->andReturn('bench-db-');
    $rawClient->shouldReceive('getOption')->with(Redis::OPT_SCAN)->andReturn(Redis::SCAN_NORETRY);
    $rawClient->shouldReceive('setOption')->with(Redis::OPT_SCAN, Redis::SCAN_RETRY)->once()->andReturn(true);
    $rawClient->shouldReceive('setOption')->with(Redis::OPT_SCAN, Redis::SCAN_NORETRY)->once()->andReturn(true);

    $scanCall = 0;
    $rawClient->shouldReceive('scan')
        ->times(3)
        ->andReturnUsing(function (&$iterator, string $pattern, int $count) use (&$scanCall): array|false {
            expect($pattern)->toBe('bench-db-bench-cache-spoolrail:handoff:*');
            expect($count)->toBe(500);
            $scanCall++;

            if ($scanCall === 1) {
                $iterator = 17;

                return ['bench-db-bench-cache-spoolrail:handoff:aaa'];
            }

            if ($scanCall === 2) {
                $iterator = 0;

                return ['bench-db-bench-cache-spoolrail:handoff:bbb'];
            }

            return false;
        });

    $cacheConnection = Mockery::mock(PhpRedisConnection::class);
    $cacheConnection->shouldReceive('client')->andReturn($rawClient);
    $cacheConnection->shouldReceive('command')
        ->with('get', ['bench-cache-spoolrail:handoff:aaa'])
        ->andReturn('spoolrail:completed');
    $cacheConnection->shouldReceive('command')
        ->with('ttl', ['bench-cache-spoolrail:handoff:aaa'])
        ->andReturn(590);
    $cacheConnection->shouldReceive('command')
        ->with('get', ['bench-cache-spoolrail:handoff:bbb'])
        ->andReturn('spoolrail:completed');
    $cacheConnection->shouldReceive('command')
        ->with('ttl', ['bench-cache-spoolrail:handoff:bbb'])
        ->andReturn(585);

    $redisManager = Mockery::mock(RedisManager::class);
    $redisManager->shouldReceive('connection')->with('cache')->andReturn($cacheConnection);

    $config = new Repository([
        'cache' => [
            'prefix' => 'bench-cache-',
            'stores' => ['redis' => ['connection' => 'cache', 'lock_connection' => 'cache']],
        ],
        'database' => ['redis' => ['options' => ['prefix' => 'bench-db-']]],
    ]);

    $store = new RedisBackendStore($redisManager, $config, 'phpredis');

    // --- Act ---
    $gate = $store->verifyHandoffLocks(2, 'spoolrail:handoff:');

    // --- Assert ---
    expect($gate->passed)->toBeTrue();
    expect($gate->name)->toBe('handoff_locks');
});

test('scans and deduplicates handoff locks safely using predis cursor loop', function (): void {
    // --- Arrange ---
    $cacheConnection = Mockery::mock(Connection::class);
    $cacheConnection->shouldReceive('command')
        ->with('scan', ['0', ['MATCH' => 'bench-db-bench-cache-spoolrail:handoff:*', 'COUNT' => 500]])
        ->andReturn(['42', ['bench-db-bench-cache-spoolrail:handoff:111']]);
    $cacheConnection->shouldReceive('command')
        ->with('scan', ['42', ['MATCH' => 'bench-db-bench-cache-spoolrail:handoff:*', 'COUNT' => 500]])
        ->andReturn(['0', [
            'bench-db-bench-cache-spoolrail:handoff:111',
            'bench-db-bench-cache-spoolrail:handoff:222',
        ]]);
    $cacheConnection->shouldReceive('command')
        ->with('get', ['bench-cache-spoolrail:handoff:111'])
        ->andReturn('spoolrail:completed');
    $cacheConnection->shouldReceive('command')
        ->with('ttl', ['bench-cache-spoolrail:handoff:111'])
        ->andReturn(599);
    $cacheConnection->shouldReceive('command')
        ->with('get', ['bench-cache-spoolrail:handoff:222'])
        ->andReturn('spoolrail:completed');
    $cacheConnection->shouldReceive('command')
        ->with('ttl', ['bench-cache-spoolrail:handoff:222'])
        ->andReturn(598);

    $redisManager = Mockery::mock(RedisManager::class);
    $redisManager->shouldReceive('connection')->with('cache')->andReturn($cacheConnection);

    $config = new Repository([
        'cache' => [
            'prefix' => 'bench-cache-',
            'stores' => ['redis' => ['connection' => 'cache', 'lock_connection' => 'cache']],
        ],
        'database' => ['redis' => ['options' => ['prefix' => 'bench-db-']]],
    ]);

    $store = new RedisBackendStore($redisManager, $config, 'predis');

    // --- Act ---
    $gate = $store->verifyHandoffLocks(2, 'spoolrail:handoff:');

    // --- Assert ---
    expect($gate->passed)->toBeTrue();
});

test('fails handoff lock verification on stray attempt keys, wrong owner, expired ttl, or count mismatch', function (): void {
    $gate = RedisBackendStore::evaluateLockRecords([
        'spoolrail:handoff:1' => ['owner' => 'spoolrail:completed', 'ttl' => 500],
        'spoolrail:handoff:2' => ['owner' => 'other-owner', 'ttl' => -1],
        'spoolrail:handoff:3:attempt' => ['owner' => 'worker-1', 'ttl' => 30],
    ], 3);

    expect($gate->passed)->toBeFalse();
    expect($gate->detail)->toContain('1 stray :attempt key(s)');
    expect($gate->detail)->toContain('expected 3 completion lock(s), found 2');
    expect($gate->detail)->toContain('1 lock(s) missing owner [spoolrail:completed]');
    expect($gate->detail)->toContain('1 lock(s) without positive TTL');
});

test('parses redis info commandstats across phpredis array, predis nested array, and raw string formats', function (): void {
    // --- Arrange ---
    $phpRedisRaw = [
        'cmdstat_set' => 'calls=100,usec=500,usec_per_call=5.00',
        'cmdstat_setex' => 'calls=100,usec=400,usec_per_call=4.00',
    ];
    $predisNestedRaw = [
        'Commandstats' => [
            'cmdstat_set' => ['calls' => '100', 'usec' => '500', 'usec_per_call' => '5.00'],
            'cmdstat_rpush' => ['calls' => '50', 'usec' => '250', 'usec_per_call' => '5.00'],
        ],
    ];
    $rawString = "# Commandstats\r\ncmdstat_set:calls=10,usec=50,usec_per_call=5.00\r\n";

    $cacheConnection = Mockery::mock(Connection::class);
    $cacheConnection->shouldReceive('command')->with('info', ['commandstats'])->andReturn($predisNestedRaw);

    $redisManager = Mockery::mock(RedisManager::class);
    $redisManager->shouldReceive('connection')->with('cache')->andReturn($cacheConnection);

    $config = new Repository([
        'cache' => ['stores' => ['redis' => ['connection' => 'cache', 'lock_connection' => 'cache']]],
    ]);

    // --- Act ---
    $profile = (new RedisBackendStore($redisManager, $config, 'predis'))->collectLimiterProfile();

    // --- Assert ---
    expect($profile['backend'])->toBe('redis');
    expect($profile['client'])->toBe('predis');
    expect($profile['total_calls'])->toBe(150);
    expect($profile['total_usec'])->toBe(750);
    expect($profile['commands'])->toHaveKeys(['set', 'rpush']);

    expect(RedisBackendStore::normalizeCommandStatsInfo($phpRedisRaw))
        ->toContain('cmdstat_set:calls=100,usec=500,usec_per_call=5.00');
    expect(RedisBackendStore::normalizeCommandStatsInfo($rawString))
        ->toBe($rawString);
});

test('resets queue db, cache db, and redis command stats', function (): void {
    // --- Arrange ---
    $queueConnection = Mockery::mock(Connection::class);
    $queueConnection->shouldReceive('command')->with('flushdb')->once();
    $queueConnection->shouldReceive('command')->with('llen', ['queues:default'])->andReturn(12);

    $cacheConnection = Mockery::mock(Connection::class);
    $cacheConnection->shouldReceive('command')->with('flushdb')->once();
    $cacheConnection->shouldReceive('command')->with('config', ['RESETSTAT'])->once();

    $redisManager = Mockery::mock(RedisManager::class);
    $redisManager->shouldReceive('connection')->with('default')->andReturn($queueConnection);
    $redisManager->shouldReceive('connection')->with('cache')->andReturn($cacheConnection);

    $config = new Repository([
        'queue' => ['connections' => ['redis' => ['connection' => 'default']]],
        'cache' => ['stores' => ['redis' => ['connection' => 'cache', 'lock_connection' => 'cache']]],
    ]);

    $store = new RedisBackendStore($redisManager, $config, 'predis');

    // --- Act ---
    $store->reset();

    // --- Assert ---
    expect($store->queueLength('default'))->toBe(12);
});

test('builds dedicated redis managers for phpredis and predis and rejects unsupported clients', function (): void {
    expect(RedisBackendStore::forClient(app(), app(Repository::class), 'phpredis'))
        ->toBeInstanceOf(RedisBackendStore::class);
    expect(RedisBackendStore::forClient(app(), app(Repository::class), 'predis'))
        ->toBeInstanceOf(RedisBackendStore::class);
    expect(fn () => RedisBackendStore::forClient(app(), app(Repository::class), 'relay'))
        ->toThrow(InvalidArgumentException::class, 'Unsupported Redis client');
});
