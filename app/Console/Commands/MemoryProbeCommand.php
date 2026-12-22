<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\Workload;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Spoolrail\Spoolrail\SpoolrailManager;
use Spoolrail\Spoolrail\Subscriptions\SubscriptionConsumer;

class MemoryProbeCommand extends Command
{
    protected $signature = 'benchmark:memory-probe
        {--driver=rabbitmq : Driver whose consumer dependencies should be resolved (rabbitmq, snssqs, pubsub)}
        {--consumer : Resolve Spoolrail consumer dependencies before signaling ready}';

    protected $description = 'Hold one benchmark process at a memory attribution boundary';

    protected $hidden = true;

    public function handle(Application $app): int
    {
        $driverRaw = $this->option('driver');
        $driver = is_string($driverRaw) ? Driver::tryFrom(strtolower(trim($driverRaw))) : null;

        if ($driver === null) {
            $this->components->error(sprintf(
                'Invalid driver [%s]. Expected one of: rabbitmq, snssqs, pubsub.',
                is_string($driverRaw) ? $driverRaw : '',
            ));

            return self::INVALID;
        }

        if ($this->option('consumer') === true) {
            $app->make(SpoolrailManager::class)->connection($driver->value);
            $app->make(SubscriptionConsumer::class)->ensureCanConsume([Workload::SUBSCRIPTION]);
        }

        $this->line('ready');
        sleep(300);

        return self::SUCCESS;
    }
}
