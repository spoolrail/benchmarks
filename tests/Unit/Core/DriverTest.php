<?php

declare(strict_types=1);

use App\Benchmarks\Core\Driver;

test('enumerates drivers in canonical order RabbitMQ, AWS, Google Pub/Sub', function (): void {
    expect(Driver::cases())->toBe([
        Driver::RabbitMq,
        Driver::SnsSqs,
        Driver::PubSub,
    ]);

    expect(array_map(static fn (Driver $driver): string => $driver->label(), Driver::cases()))->toBe([
        'RabbitMQ',
        'AWS (SNS/SQS)',
        'Google Pub/Sub',
    ]);
});

test('distinguishes local broker from emulator drivers and maps Compose service names', function (): void {
    expect(Driver::RabbitMq->isEmulator())->toBeFalse();
    expect(Driver::RabbitMq->dockerServiceName())->toBe('rabbitmq1');

    expect(Driver::SnsSqs->isEmulator())->toBeTrue();
    expect(Driver::SnsSqs->dockerServiceName())->toBe('aws');

    expect(Driver::PubSub->isEmulator())->toBeTrue();
    expect(Driver::PubSub->dockerServiceName())->toBe('pubsub');
});
