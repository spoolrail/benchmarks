<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Drivers\PubSubEmulatorAdapter;
use App\Benchmarks\Environment\ContainerTelemetry;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\SpoolrailManager;

afterEach(function (): void {
    putenv('PUBSUB_EMULATOR_HOST');
});

test('verifies pubsub emulator availability via topics rest endpoint', function (): void {
    // --- Arrange ---
    putenv('PUBSUB_EMULATOR_HOST=127.0.0.1:8086');
    Http::fake([
        'http://127.0.0.1:8086/v1/projects/spoolrail/topics' => Http::sequence()
            ->push(['topics' => []], 200)
            ->push('unavailable', 503),
    ]);

    // --- Act & Assert ---
    app(PubSubEmulatorAdapter::class)->verifyAvailable();

    expect(fn () => app(PubSubEmulatorAdapter::class)->verifyAvailable())
        ->toThrow(RuntimeException::class, 'health check failed');
});

test('provisions and cleans up isolated pubsub project resources while keeping endpoint and credentials unset', function (): void {
    // --- Arrange ---
    putenv('PUBSUB_EMULATOR_HOST=127.0.0.1:8086');
    Http::fake([
        'http://127.0.0.1:8086/*' => Http::response([], 200),
    ]);
    $adapter = app(PubSubEmulatorAdapter::class);

    // --- Act ---
    $context = $adapter->prepareIsolatedEnvironment('Run_99', [
        'subscriptions' => 2,
        'message_ordering' => true,
        'exactly_once' => false,
        'receive_batch_size' => 100,
    ]);
    $adapter->cleanupEnvironment($context);

    // --- Assert ---
    expect($context['driver'])->toBe(Driver::PubSub->value);
    expect($context['project_id'])->toBe('bench-run-99');
    expect($context['topics'])->toBe([Workload::TOPIC]);
    expect($context['subscriptions'])->toBe([
        'benchmarks--benchmark-orders',
        'benchmarks--benchmark-orders-02',
    ]);
    expect($context['env'])->toMatchArray([
        'SPOOLRAIL_CONNECTION' => 'pubsub',
        'GOOGLE_CLOUD_PROJECT' => 'bench-run-99',
        'PUBSUB_EMULATOR_HOST' => '127.0.0.1:8086',
        'SPOOLRAIL_GOOGLE_CREDENTIALS' => '',
        'SPOOLRAIL_GOOGLE_PUBSUB_ENDPOINT' => '',
        'SPOOLRAIL_PUBSUB_MESSAGE_ORDERING' => 'true',
        'SPOOLRAIL_PUBSUB_EXACTLY_ONCE' => 'false',
        'SPOOLRAIL_PUBSUB_RECEIVE_BATCH_SIZE' => '100',
    ]);
    expect(config('spoolrail.connections.pubsub.endpoint'))->toBeNull();
    expect(config('spoolrail.connections.pubsub.credentials'))->toBeNull();

    $calls = Http::recorded()
        ->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
        ->values()
        ->all();

    expect($calls)->toBe([
        'PUT /v1/projects/bench-run-99/topics/benchmark-orders',
        'PUT /v1/projects/bench-run-99/subscriptions/benchmarks--benchmark-orders',
        'PUT /v1/projects/bench-run-99/subscriptions/benchmarks--benchmark-orders-02',
        'DELETE /v1/projects/bench-run-99/subscriptions/benchmarks--benchmark-orders',
        'DELETE /v1/projects/bench-run-99/subscriptions/benchmarks--benchmark-orders-02',
        'DELETE /v1/projects/bench-run-99/topics/benchmark-orders',
    ]);

    $topicPut = Http::recorded()->first();
    expect($topicPut)->not->toBeNull();
    expect($topicPut[0]->body())->toBe('{}');
});

test('seeds pubsub backlog in 500-message rest batches with base64 message envelopes', function (): void {
    // --- Arrange ---
    $batchSizes = [];
    Http::fake(function (Request $request) use (&$batchSizes) {
        $data = $request->data();
        $messages = is_array($data['messages'] ?? null) ? $data['messages'] : [];
        $batchSizes[] = count($messages);

        return Http::response([
            'messageIds' => array_map(
                static fn (int $i): string => "msg-$i",
                range(1, count($messages)),
            ),
        ], 200);
    });

    $adapter = app(PubSubEmulatorAdapter::class);

    // --- Act ---
    $seeded = $adapter->seedBacklog([
        'project_id' => 'bench-seed-1',
        'emulator_host' => '127.0.0.1:8086',
        'message_ordering' => true,
    ], Workload::TOPIC, 502, 100);

    // --- Assert ---
    expect($seeded)->toBe(502);
    expect($batchSizes)->toBe([500, 2]);

    $envelope = new MessageEnvelope;
    $message = Workload::message(128)->withPublishedAt(CarbonImmutable::parse('2026-12-10T18:00:00.250Z'));
    $orderedPayload = PubSubEmulatorAdapter::buildRestPublishMessages([$message], true, $envelope);
    $unorderedPayload = PubSubEmulatorAdapter::buildRestPublishMessages([$message], false, $envelope);

    expect($orderedPayload[0]['orderingKey'])->toBe('spoolrail');
    expect($unorderedPayload[0])->not->toHaveKey('orderingKey');

    $decoded = $envelope->decode((string) base64_decode($orderedPayload[0]['data'], true));
    expect($decoded->id)->toBe($message->id);
    expect($decoded->payload)->toBe($message->payload);
});

test('reports zero emulator queue counts alongside container cpu seconds', function (): void {
    // --- Arrange ---
    $telemetry = Mockery::mock(ContainerTelemetry::class);
    $adapter = new PubSubEmulatorAdapter(
        app(Factory::class),
        app(Repository::class),
        app(MessageEnvelope::class),
        app(SpoolrailManager::class),
        $telemetry,
    );
    $telemetry->shouldReceive('containerCpuSeconds')->with($adapter->containerNames()[0])->andReturn(3.75);

    // --- Act ---
    $state = $adapter->inspectQueueState(['project_id' => 'bench-cpu'], Workload::SUBSCRIPTION);

    // --- Assert ---
    expect($state->ready)->toBe(0);
    expect($state->unacknowledged)->toBe(0);
    expect($state->containerCpuSeconds)->toBe(3.75);
});
