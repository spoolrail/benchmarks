<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Suites\SuiteSupport;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Throwable;

class BenchmarkSlotCommand extends Command
{
    protected $signature = 'benchmark:_slot
        {suite : Suite to execute}
        {--driver=rabbitmq : Driver to execute}
        {--store=redis : Handoff lock store (redis or mysql)}
        {--quick : Run a single unprofiled ballpark iteration}
        {--single : Execute a single comparison slot (1 run, profile only when --profile is set)}
        {--profile : Collect limiter profile data}
        {--label= : Optional tag for the run}
        {--output-json= : Temporary destination path for RunArtifact handoff}';

    protected $description = 'Internal production-parity runner for benchmark and comparison subprocesses';

    protected $hidden = true;

    public function handle(Application $app, Repository $configRepo): int
    {
        $suiteRaw = (string) $this->argument('suite');
        $driverRaw = is_string($this->option('driver')) ? $this->option('driver') : 'rabbitmq';
        $storeRaw = is_string($this->option('store')) ? $this->option('store') : 'redis';
        $quick = $this->option('quick') === true;
        $single = $this->option('single') === true;
        $labelRaw = $this->option('label');
        $label = is_string($labelRaw) && trim($labelRaw) !== '' ? trim($labelRaw) : null;
        $outputJsonRaw = $this->option('output-json');
        $outputJson = is_string($outputJsonRaw) ? trim($outputJsonRaw) : '';

        if ($outputJson === '') {
            $this->components->error('Option --output-json is required.');

            return self::INVALID;
        }

        try {
            $built = SuiteSupport::buildRunConfig(
                configRepo: $configRepo,
                suiteRaw: $suiteRaw,
                driverRaw: $driverRaw,
                storeRaw: $storeRaw,
                quick: $quick,
                label: $label,
                profile: $single ? $this->option('profile') === true : ! $quick,
            );
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $config = $built['config'];

        if ($single) {
            $config = new RunConfig(
                suite: $config->suite,
                driver: $config->driver,
                runs: 1,
                quick: false,
                durationSeconds: $config->durationSeconds,
                warmupSeconds: $config->warmupSeconds,
                payloadBytes: $config->payloadBytes,
                prefetchValues: $config->prefetchValues,
                cacheStore: $config->cacheStore,
                redisClient: $config->redisClient,
                subscriptions: $config->subscriptions,
                activeSubscriptions: $config->activeSubscriptions,
                processes: $config->processes,
                soakSeconds: $config->soakSeconds,
                handoffDelayUs: $config->handoffDelayUs,
                label: $config->label,
                profile: $this->option('profile') === true,
                opcacheCli: $config->opcacheCli,
                jit: $config->jit,
            );
        }

        try {
            $suite = SuiteSupport::makeSuite($app, $config->suite);
            $artifact = $suite->run(
                $config,
                $single ? null : fn (string $message) => $this->components->info($message),
                $built['options'],
            );
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $encoded = json_encode(
            $artifact->toSlotArray(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        )."\n";

        if (file_put_contents($outputJson, $encoded) === false) {
            $this->components->error("Could not write temporary slot data to [{$outputJson}].");

            return self::FAILURE;
        }

        return $artifact->verification->passed() ? self::SUCCESS : self::FAILURE;
    }
}
