<?php

declare(strict_types=1);

use App\Benchmarks\Core\Workload;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Spoolrail\Spoolrail\Jobs\HandleMessageJob;
use Spoolrail\Spoolrail\TransportContext;

test('records the transported subscription and delivery observation in a real queue payload', function (): void {
    // --- Arrange ---
    $_ENV['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'] = 'true';
    $_SERVER['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'] = 'true';

    try {
        $this->refreshApplication();
        $payload = null;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payload): void {
            $payload = $event->job->payload();
        });
        $message = Workload::message()->withTransport(new TransportContext(
            driver: 'rabbitmq',
            connectionName: 'rabbitmq',
            topic: Workload::TOPIC,
            subscription: Workload::SUBSCRIPTION,
            headers: [],
            redelivered: true,
        ));

        // --- Act ---
        $before = hrtime(true);
        app('queue')->connection('sync')->push(new HandleMessageJob($message), queue: Workload::SUBSCRIPTION);
        $after = hrtime(true);

        // --- Assert ---
        expect($payload['spoolrail_benchmark']['subscription'])->toBe(Workload::SUBSCRIPTION);
        expect($payload['spoolrail_benchmark']['redelivered'])->toBeTrue();
        expect($payload['spoolrail_benchmark']['handed_off_at_nanoseconds'])->toBeBetween($before, $after);
    } finally {
        Queue::createPayloadUsing(null);
        unset($_ENV['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS'], $_SERVER['SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS']);
    }
});
