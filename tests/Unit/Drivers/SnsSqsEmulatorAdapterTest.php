<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Drivers\SnsSqsEmulatorAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Spoolrail\Spoolrail\MessageEnvelope;

test('verifies ministack availability via health endpoint', function (): void {
    // --- Arrange ---
    Http::fake([
        'http://127.0.0.1:4567/_ministack/health' => Http::sequence()
            ->push(['status' => 'ok'], 200)
            ->push('down', 503),
    ]);

    // --- Act & Assert ---
    app(SnsSqsEmulatorAdapter::class)->verifyAvailable();

    expect(fn () => app(SnsSqsEmulatorAdapter::class)->verifyAvailable())
        ->toThrow(RuntimeException::class, 'health check failed');
});

test('isolates aws emulator runs with a 12-digit account id and matching subprocess env overrides', function (): void {
    // --- Arrange ---
    $adapter = app(SnsSqsEmulatorAdapter::class);

    // --- Act ---
    $context = $adapter->prepareIsolatedEnvironment('aws-run-1', [
        'fifo' => false,
        'receive_batch_size' => 5,
        'subscriptions' => 4,
        'active_subscriptions' => 2,
        'capture_handoffs' => true,
        'ensure_topology' => false,
    ]);

    // --- Assert ---
    expect($context['driver'])->toBe(Driver::SnsSqs->value);
    expect($context['account_id'])->toMatch('/^\d{12}$/');
    expect($context['fifo'])->toBeFalse();
    expect($context['env'])->toMatchArray([
        'SPOOLRAIL_CONNECTION' => 'snssqs',
        'AWS_ACCESS_KEY_ID' => $context['account_id'],
        'AWS_ACCOUNT_ID' => $context['account_id'],
        'SPOOLRAIL_SNSSQS_ACCOUNT_ID' => $context['account_id'],
        'SPOOLRAIL_AWS_FIFO' => 'false',
        'SPOOLRAIL_AWS_RECEIVE_BATCH_SIZE' => '5',
        'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => '4',
        'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => '2',
        'BENCHMARK_CAPTURE_HANDOFFS' => 'true',
    ]);
    expect(config('spoolrail.connections.snssqs.account_id'))->toBe($context['account_id']);
    expect(config('spoolrail.connections.snssqs.key'))->toBe($context['account_id']);
    expect(config('spoolrail.connections.snssqs.fifo'))->toBeFalse();
});

test('builds raw-delivery sqs batch entries decodable by spoolrail message envelope for fifo and standard queues', function (): void {
    // --- Arrange ---
    $envelope = new MessageEnvelope;
    $message = Workload::message(128)->withPublishedAt(CarbonImmutable::parse('2026-12-10T18:00:00.123Z'));

    // --- Act ---
    $fifoEntries = SnsSqsEmulatorAdapter::buildSqsBatchEntries([$message], true, $envelope);
    $standardEntries = SnsSqsEmulatorAdapter::buildSqsBatchEntries([$message], false, $envelope);

    // --- Assert ---
    expect($fifoEntries)->toHaveCount(1);
    expect($fifoEntries[0]['Id'])->toBe('0');
    expect($fifoEntries[0]['MessageGroupId'])->toBe('spoolrail');
    expect($fifoEntries[0]['MessageDeduplicationId'])->toBe($message->id);

    $decoded = $envelope->decode($fifoEntries[0]['MessageBody']);
    expect($decoded->id)->toBe($message->id);
    expect($decoded->type)->toBe(Workload::EVENT_TYPE);
    expect($decoded->payload)->toBe($message->payload);

    expect($standardEntries[0])->not->toHaveKey('MessageGroupId');
    expect($standardEntries[0])->not->toHaveKey('MessageDeduplicationId');
    expect($standardEntries[0]['MessageBody'])->toBe($fifoEntries[0]['MessageBody']);
});

test('distributes active and idle subscriptions across topics when handoff capture is enabled', function (): void {
    // --- Act ---
    $plan = SnsSqsEmulatorAdapter::subscriptionTopicPlan(4, 2, true);

    // --- Assert ---
    expect($plan)->toHaveCount(4);
    expect(array_count_values($plan))->toEqual([
        Workload::TOPIC => 2,
        Workload::IDLE_TOPIC => 2,
    ]);
});
