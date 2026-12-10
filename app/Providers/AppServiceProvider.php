<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use Override;
use Spoolrail\Spoolrail\Jobs\HandleMessageJob;

class AppServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        $captureHandoffs = config('benchmarks.capture_handoffs') === true;
        $delay = Config::integer('benchmarks.handoff_delay_microseconds');

        if (! $captureHandoffs && $delay <= 0) {
            return;
        }

        Queue::createPayloadUsing(
            static function (string $_connection, string $_queue, array $payload) use ($captureHandoffs, $delay): array {
                $data = $payload['data'] ?? null;
                $job = is_array($data) ? ($data['command'] ?? null) : null;

                if (! $job instanceof HandleMessageJob) {
                    return [];
                }

                if ($delay > 0) {
                    usleep($delay);
                }

                if (! $captureHandoffs) {
                    return [];
                }

                return [
                    'spoolrail_benchmark' => [
                        'subscription' => $job->message->transport?->subscription,
                        'handed_off_at_nanoseconds' => hrtime(true),
                        'redelivered' => $job->message->transport?->redelivered,
                    ],
                ];
            },
        );
    }
}
