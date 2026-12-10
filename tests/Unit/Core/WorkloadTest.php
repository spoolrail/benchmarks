<?php

declare(strict_types=1);

use App\Benchmarks\Core\DiscardMessage;
use App\Benchmarks\Core\Workload;
use Spoolrail\Spoolrail\Message;

test('generates deterministic order.placed payloads matching exact target byte sizes', function (int $targetBytes): void {
    // --- Act ---
    $first = Workload::payload($targetBytes);
    $second = Workload::payload($targetBytes);
    $encoded = json_encode($first, JSON_THROW_ON_ERROR);

    // --- Assert ---
    expect($first)->toBe($second);
    expect($first['order_id'])->toBe('ord_000042');
    expect($first['currency'])->toBe('USD');
    expect(strlen($encoded))->toBe($targetBytes);
})->with([
    'small 100 B' => [100],
    'medium 16 KiB' => [16_384],
    'large 128 KiB' => [131_072],
]);

test('builds valid spoolrail messages and handles them with DiscardMessage', function (): void {
    // --- Arrange ---
    $message = Workload::message(16_384);
    $handler = new DiscardMessage;

    // --- Act ---
    $handler->handle($message);

    // --- Assert ---
    expect($message)->toBeInstanceOf(Message::class);
    expect($message->type)->toBe(Workload::EVENT_TYPE);
    expect(strlen(json_encode($message->payload, JSON_THROW_ON_ERROR)))->toBe(16_384);
});

test('formats numbered subscription names consistently', function (): void {
    expect(Workload::subscription(1))->toBe('benchmark-orders');
    expect(Workload::subscription(2))->toBe('benchmark-orders-02');
    expect(Workload::subscription(14))->toBe('benchmark-orders-14');
});
