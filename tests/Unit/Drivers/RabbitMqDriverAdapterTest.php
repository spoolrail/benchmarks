<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Drivers\RabbitMqDriverAdapter;
use App\Benchmarks\Environment\ContainerTelemetry;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\RabbitMq\Connector;
use Spoolrail\Spoolrail\SpoolrailManager;

test('verifies three-node rabbitmq cluster availability via management api', function (): void {
    // --- Arrange ---
    Http::fake([
        '*/api/nodes' => Http::response([
            ['name' => 'rabbit@rabbitmq1', 'running' => true],
            ['name' => 'rabbit@rabbitmq2', 'running' => true],
            ['name' => 'rabbit@rabbitmq3', 'running' => true],
        ]),
    ]);

    // --- Act & Assert ---
    app(RabbitMqDriverAdapter::class)->verifyAvailable();

    Http::assertSent(fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/api/nodes'));
});

test('prepares and cleans up an ephemeral isolated vhost with subprocess env overrides', function (): void {
    // --- Arrange ---
    Http::fake([
        '*' => Http::response([], 204),
    ]);
    $adapter = app(RabbitMqDriverAdapter::class);

    // --- Act ---
    $context = $adapter->prepareIsolatedEnvironment('run-42', [
        'queue_type' => 'quorum',
        'subscriptions' => 5,
        'active_subscriptions' => 3,
        'prefetch' => 25,
        'processes' => 2,
        'capture_handoffs' => true,
        'ensure_topology' => false,
    ]);
    $adapter->cleanupEnvironment($context);

    // --- Assert ---
    expect($context['driver'])->toBe(Driver::RabbitMq->value);
    expect($context['vhost'])->toBe('bench-quorum-run-42');
    expect($context['queue_type'])->toBe('quorum');
    expect($context['env'])->toMatchArray([
        'SPOOLRAIL_CONNECTION' => 'rabbitmq',
        'RABBITMQ_VHOST' => 'bench-quorum-run-42',
        'SPOOLRAIL_RABBITMQ_PREFETCH' => '25',
        'SPOOLRAIL_CONSUMER_PROCESSES' => '2',
        'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => '5',
        'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => '3',
        'BENCHMARK_CAPTURE_HANDOFFS' => 'true',
    ]);

    $vhostCalls = Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/api/vhosts/'))
        ->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
        ->values()
        ->all();

    expect($vhostCalls)->toBe([
        'DELETE /api/vhosts/bench-quorum-run-42',
        'PUT /api/vhosts/bench-quorum-run-42',
        'DELETE /api/vhosts/bench-quorum-run-42',
    ]);
});

test('enforces exact classic entry-node and three-member quorum queue placement', function (): void {
    RabbitMqDriverAdapter::assertQueuePlacement('classic', [
        'type' => 'classic',
        'node' => 'rabbit@rabbitmq1',
    ]);

    RabbitMqDriverAdapter::assertQueuePlacement('quorum', [
        'type' => 'quorum',
        'leader' => 'rabbit@rabbitmq1',
        'members' => ['rabbit@rabbitmq3', 'rabbit@rabbitmq1', 'rabbit@rabbitmq2'],
    ]);

    expect(fn () => RabbitMqDriverAdapter::assertQueuePlacement('classic', [
        'type' => 'classic',
        'node' => 'rabbit@rabbitmq2',
    ]))->toThrow(RuntimeException::class, 'entry node');

    expect(fn () => RabbitMqDriverAdapter::assertQueuePlacement('quorum', [
        'type' => 'quorum',
        'leader' => 'rabbit@rabbitmq2',
        'members' => ['rabbit@rabbitmq1', 'rabbit@rabbitmq2', 'rabbit@rabbitmq3'],
    ]))->toThrow(RuntimeException::class, 'expected leader');

    expect(fn () => RabbitMqDriverAdapter::assertQueuePlacement('quorum', [
        'type' => 'classic',
        'leader' => 'rabbit@rabbitmq1',
        'members' => ['rabbit@rabbitmq1', 'rabbit@rabbitmq2', 'rabbit@rabbitmq3'],
    ]))->toThrow(RuntimeException::class, 'not [quorum]');
});

test('inspects queue ready and unacknowledged counts alongside container cpu telemetry', function (): void {
    // --- Arrange ---
    Http::fake([
        '*/api/queues/bench-classic-run-1/benchmarks--benchmark-orders' => Http::response([
            'messages_ready' => 420,
            'messages_unacknowledged' => 12,
        ]),
    ]);

    $telemetry = Mockery::mock(ContainerTelemetry::class);

    $adapter = new RabbitMqDriverAdapter(
        app(),
        app(Factory::class),
        app(Repository::class),
        app(Connector::class),
        app(MessageEnvelope::class),
        app(SpoolrailManager::class),
        $telemetry,
    );

    $cpus = [1.25, 0.5, 0.25];
    foreach ($adapter->containerNames() as $index => $containerName) {
        $telemetry->shouldReceive('containerCpuSeconds')->with($containerName)->andReturn($cpus[$index]);
    }

    // --- Act ---
    $state = $adapter->inspectQueueState(['vhost' => 'bench-classic-run-1'], 'benchmark-orders');

    // --- Assert ---
    expect($state->ready)->toBe(420);
    expect($state->unacknowledged)->toBe(12);
    expect($state->containerCpuSeconds)->toBe(2.0);
});
