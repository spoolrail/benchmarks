<?php

declare(strict_types=1);

use App\Benchmarks\Core\DiscardMessage;
use App\Benchmarks\Core\Workload;
use Illuminate\Support\Facades\Config;
use Spoolrail\Spoolrail\Facades\Spoolrail;

$connection = Config::string('spoolrail.default', 'rabbitmq');
$subscriptions = Config::integer('benchmarks.consumer_subscriptions');

$captureHandoffs = config('benchmarks.capture_handoffs') === true;
$activeSubscriptions = Config::integer('benchmarks.active_consumer_subscriptions');

for ($index = 1; $index <= $subscriptions; $index++) {
    $active = intdiv($index * $activeSubscriptions, $subscriptions)
        > intdiv(($index - 1) * $activeSubscriptions, $subscriptions);
    $subscription = Spoolrail::subscribe(
        $captureHandoffs && ! $active
            ? Workload::IDLE_TOPIC
            : Workload::TOPIC,
        Workload::subscription($index),
        DiscardMessage::class,
    )
        ->onConnection($connection);

    if ($captureHandoffs) {
        $subscription->onQueue(Workload::subscription($index));
    }
}
