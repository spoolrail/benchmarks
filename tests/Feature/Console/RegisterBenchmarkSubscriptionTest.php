<?php

declare(strict_types=1);

use App\Benchmarks\Core\DiscardMessage;
use App\Benchmarks\Core\Workload;
use Illuminate\Queue\Queue;
use Illuminate\Support\Env;
use Spoolrail\Spoolrail\Subscriptions\SubscriptionRegistry;

test('registers the benchmark subscription through the Spoolrail route', function (): void {
    $subscription = app(SubscriptionRegistry::class)->findOrFail('benchmark-orders');

    expect($subscription->topic())->toBe('benchmark-orders');
    expect($subscription->handlerClass())->toBe(DiscardMessage::class);
    expect($subscription->connectionName('array'))->toBe('rabbitmq');
    expect($subscription->queueConnectionName())->toBeNull();
    expect($subscription->queueName())->toBeNull();
});

test('routes benchmark subscriptions to the configured Spoolrail default driver', function (string $driver): void {
    $previous = getenv('SPOOLRAIL_CONNECTION');
    Env::getRepository()->clear('SPOOLRAIL_CONNECTION');
    putenv("SPOOLRAIL_CONNECTION={$driver}");
    $_ENV['SPOOLRAIL_CONNECTION'] = $driver;
    $_SERVER['SPOOLRAIL_CONNECTION'] = $driver;

    try {
        $this->refreshApplication();
        $subscription = app(SubscriptionRegistry::class)->findOrFail('benchmark-orders');

        expect($subscription->connectionName('array'))->toBe($driver);
    } finally {
        Env::getRepository()->clear('SPOOLRAIL_CONNECTION');
        if (is_string($previous)) {
            putenv("SPOOLRAIL_CONNECTION={$previous}");
            $_ENV['SPOOLRAIL_CONNECTION'] = $previous;
            $_SERVER['SPOOLRAIL_CONNECTION'] = $previous;
        } else {
            putenv('SPOOLRAIL_CONNECTION');
            unset($_ENV['SPOOLRAIL_CONNECTION'], $_SERVER['SPOOLRAIL_CONNECTION']);
        }
    }
})->with(['rabbitmq', 'snssqs', 'pubsub']);

test('registers the configured consumer resource subscriptions', function (): void {
    // --- Arrange ---
    $_ENV['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'] = '3';
    $_SERVER['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'] = '3';

    try {
        // --- Act ---
        $this->refreshApplication();
        $subscriptions = app(SubscriptionRegistry::class)->all();

        // --- Assert ---
        expect(array_map(
            static fn ($subscription): string => $subscription->name(),
            $subscriptions,
        ))->toBe([
            Workload::SUBSCRIPTION,
            'benchmark-orders-02',
            'benchmark-orders-03',
        ]);
    } finally {
        unset(
            $_ENV['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'],
            $_SERVER['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'],
        );
    }
});

test('assigns observable queues only for the focused runtime profile', function (): void {
    // --- Arrange ---
    $_ENV['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'] = '2';
    $_SERVER['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'] = '2';
    $_ENV['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'] = 'true';
    $_SERVER['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'] = 'true';

    try {
        // --- Act ---
        $this->refreshApplication();
        $subscriptions = app(SubscriptionRegistry::class)->all();

        // --- Assert ---
        expect(array_map(
            static fn ($subscription): ?string => $subscription->queueName(),
            $subscriptions,
        ))->toBe([
            Workload::SUBSCRIPTION,
            'benchmark-orders-02',
        ]);
    } finally {
        Queue::createPayloadUsing(null);
        unset(
            $_ENV['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'],
            $_SERVER['SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS'],
            $_ENV['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'],
            $_SERVER['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'],
        );
    }
});
