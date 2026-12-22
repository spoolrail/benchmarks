<?php

declare(strict_types=1);

use App\Benchmarks\Backends\DatabaseBackendStore;
use Illuminate\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\RedisManager;

test('creates cache tables, resets database locks and redis queue, and verifies completed lock rows', function (): void {
    // --- Arrange ---
    config()->set('database.default', 'sqlite');
    config()->set('database.connections.sqlite.database', ':memory:');
    config()->set('cache.prefix', 'bench-cache-');
    config()->set('cache.stores.database.connection', 'sqlite');
    config()->set('cache.stores.database.lock_connection', 'sqlite');

    $queueConnection = Mockery::mock(RedisConnection::class);
    $queueConnection->shouldReceive('command')->with('flushdb')->once();
    $queueConnection->shouldReceive('command')->with('llen', ['queues:default'])->andReturn(2);

    $redisManager = Mockery::mock(RedisManager::class);
    $redisManager->shouldReceive('connection')->with('default')->andReturn($queueConnection);

    $store = new DatabaseBackendStore(
        app(DatabaseManager::class),
        $redisManager,
        app(Repository::class),
    );

    // --- Act ---
    $store->reset();

    $future = time() + 600;
    app(DatabaseManager::class)->connection('sqlite')->table('cache_locks')->insert([
        ['key' => 'bench-cache-spoolrail:handoff:aaa', 'owner' => 'spoolrail:completed', 'expiration' => $future],
        ['key' => 'bench-cache-spoolrail:handoff:bbb', 'owner' => 'spoolrail:completed', 'expiration' => $future],
    ]);

    $passedGate = $store->verifyHandoffLocks(2, 'spoolrail:handoff:');
    $profile = $store->collectLimiterProfile();

    // --- Assert ---
    expect($store->queueLength('default'))->toBe(2);
    expect($passedGate->passed)->toBeTrue();
    expect($passedGate->name)->toBe('handoff_locks');
    expect($profile['backend'])->toBe('database');
    expect($profile['driver'])->toBe('sqlite');
    expect($profile['lock_table'])->toBe('cache_locks');
    expect($profile['explains'])->not->toBeEmpty();
});

test('fails database handoff lock verification on stray attempt rows, wrong owners, or expired rows', function (): void {
    $now = 1_700_000_000;

    $gate = DatabaseBackendStore::evaluateLockRows([
        'bench-cache-spoolrail:handoff:1' => ['owner' => 'spoolrail:completed', 'expiration' => $now + 300],
        'bench-cache-spoolrail:handoff:2' => ['owner' => 'other', 'expiration' => $now - 5],
        'bench-cache-spoolrail:handoff:3:attempt' => ['owner' => 'worker', 'expiration' => $now + 60],
    ], 3, $now);

    expect($gate->passed)->toBeFalse();
    expect($gate->detail)->toContain('1 stray :attempt row(s)');
    expect($gate->detail)->toContain('expected 3 completion lock row(s), found 2');
    expect($gate->detail)->toContain('1 lock row(s) missing owner [spoolrail:completed]');
    expect($gate->detail)->toContain('1 lock row(s) with non-future expiration');
});

test('ensures, resets, counts, and profiles outbox_publications rows', function (): void {
    // --- Arrange ---
    config()->set('database.default', 'sqlite');
    config()->set('database.connections.sqlite.database', ':memory:');
    config()->set('spoolrail.outbox.database_connection', 'sqlite');

    $store = new DatabaseBackendStore(
        app(DatabaseManager::class),
        Mockery::mock(RedisManager::class),
        app(Repository::class),
    );

    // --- Act ---
    $store->ensureOutboxTables();
    app(DatabaseManager::class)->connection('sqlite')->table('outbox_publications')->insert([
        [
            'connection' => 'rabbitmq',
            'topic' => 'benchmark-orders',
            'message' => '{"id":"01900000-0000-7000-8000-000000000001"}',
            'headers' => '[]',
            'ordering_key' => null,
            'last_error' => null,
            'created_at' => '2026-12-10 00:00:00',
            'updated_at' => '2026-12-10 00:00:00',
        ],
        [
            'connection' => 'rabbitmq',
            'topic' => 'benchmark-orders',
            'message' => '{"id":"01900000-0000-7000-8000-000000000002"}',
            'headers' => '[]',
            'ordering_key' => null,
            'last_error' => null,
            'created_at' => '2026-12-10 00:00:00',
            'updated_at' => '2026-12-10 00:00:00',
        ],
    ]);

    app(DatabaseManager::class)->connection('sqlite')->table('outbox_locks')->insert([
        'name' => 'publish',
        'owner' => 'killed-publisher',
        'expires_at' => time() + 120,
    ]);

    $beforeReset = $store->outboxRowCount();
    $profile = $store->collectOutboxLimiterProfile();
    $store->resetOutbox();
    $afterReset = $store->outboxRowCount();

    // --- Assert ---
    expect($beforeReset)->toBe(2);
    expect($afterReset)->toBe(0);
    expect(app(DatabaseManager::class)->connection('sqlite')->table('outbox_locks')->count())->toBe(0);
    expect($profile['backend'])->toBe('database');
    expect($profile['driver'])->toBe('sqlite');
    expect($profile['outbox_table'])->toBe('outbox_publications');
    expect($profile['explains'])->toHaveCount(2);
    expect($profile['explains'][0]['shape'])->toBe('outbox_next_head');
    expect($profile['explains'][1]['shape'])->toBe('outbox_lanes');
});
