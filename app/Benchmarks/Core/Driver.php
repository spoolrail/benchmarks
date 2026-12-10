<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

enum Driver: string
{
    case RabbitMq = 'rabbitmq';
    case SnsSqs = 'snssqs';
    case PubSub = 'pubsub';

    public function label(): string
    {
        return match ($this) {
            self::RabbitMq => 'RabbitMQ',
            self::SnsSqs => 'AWS (SNS/SQS)',
            self::PubSub => 'Google Pub/Sub',
        };
    }

    public function isEmulator(): bool
    {
        return $this !== self::RabbitMq;
    }

    public function dockerServiceName(): string
    {
        return match ($this) {
            self::RabbitMq => 'rabbitmq1',
            self::SnsSqs => 'aws',
            self::PubSub => 'pubsub',
        };
    }
}
