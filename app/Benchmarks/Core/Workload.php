<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use InvalidArgumentException;
use Spoolrail\Spoolrail\Message;

class Workload
{
    public const string SUBSCRIPTION = 'benchmark-orders';

    public const string TOPIC = 'benchmark-orders';

    public const string IDLE_TOPIC = 'benchmark-idle';

    public const string EVENT_TYPE = 'order.placed';

    private const string PADDING_PATTERN = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function subscription(int $index): string
    {
        if ($index < 1) {
            throw new InvalidArgumentException('Subscription index must be at least 1.');
        }

        return $index === 1
            ? self::SUBSCRIPTION
            : self::SUBSCRIPTION.'-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Build a deterministic order.placed payload targeting the given JSON byte size.
     *
     * For targets >= 97 bytes (including 100 B, 16 KiB, and 128 KiB), the JSON-encoded
     * payload matches $targetBytes to the exact byte.
     *
     * @return array<string, mixed>
     */
    public static function payload(int $targetBytes = 100): array
    {
        if ($targetBytes < 1) {
            throw new InvalidArgumentException('Target payload size must be at least 1 byte.');
        }

        $base = [
            'order_id' => 'ord_000042',
            'customer_id' => 'cus_001337',
            'total_minor' => 12_990,
            'currency' => 'USD',
        ];

        $emptyPadded = [...$base, 'pad' => ''];
        $overheadBytes = strlen(json_encode($emptyPadded, JSON_THROW_ON_ERROR));

        if ($targetBytes < $overheadBytes) {
            return $base;
        }

        $padLength = $targetBytes - $overheadBytes;
        $repeats = intdiv($padLength, strlen(self::PADDING_PATTERN)) + 1;
        $padding = substr(str_repeat(self::PADDING_PATTERN, $repeats), 0, $padLength);

        return [...$base, 'pad' => $padding];
    }

    public static function message(int $targetBytes = 100): Message
    {
        return Message::make(self::EVENT_TYPE, self::payload($targetBytes));
    }
}
