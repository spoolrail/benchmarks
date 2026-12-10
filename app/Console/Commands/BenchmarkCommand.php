<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Core\Suite;
use App\Benchmarks\Environment\EnvironmentInspector;
use App\Benchmarks\Reporting\MarkdownReportRenderer;
use App\Benchmarks\Reporting\ReportWriter;
use App\Benchmarks\Suites\MemorySuite;
use App\Benchmarks\Suites\OutboxSuite;
use App\Benchmarks\Suites\ResourcesSuite;
use App\Benchmarks\Suites\RuntimeSuite;
use App\Benchmarks\Suites\SuiteSupport;
use App\Benchmarks\Suites\ThroughputSuite;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class BenchmarkCommand extends Command
{
    protected $signature = 'benchmark
        {suite=throughput : Suite to run (throughput, runtime, resources, memory, outbox)}
        {--driver=rabbitmq : Driver to benchmark (rabbitmq, snssqs, pubsub)}
        {--store=redis : Handoff lock store (redis, mysql)}
        {--quick : Run a single unprofiled ballpark iteration}
        {--label= : Optional tag for the report title and filename}';

    protected $description = 'Run a Spoolrail benchmark suite and save a Markdown report';

    public function handle(
        Application $app,
        Repository $configRepo,
        ReportWriter $writer,
        MarkdownReportRenderer $markdownRenderer,
    ): int {
        $suiteRaw = (string) $this->argument('suite');
        $driverRaw = is_string($this->option('driver')) ? $this->option('driver') : 'rabbitmq';
        $storeRaw = is_string($this->option('store')) ? $this->option('store') : 'redis';
        $quick = $this->option('quick') === true;
        $labelRaw = $this->option('label');
        $label = is_string($labelRaw) && trim($labelRaw) !== '' ? trim($labelRaw) : null;

        try {
            $built = SuiteSupport::buildRunConfig(
                configRepo: $configRepo,
                suiteRaw: $suiteRaw,
                driverRaw: $driverRaw,
                storeRaw: $storeRaw,
                quick: $quick,
                label: $label,
                profile: ! $quick,
            );
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        $config = $built['config'];

        try {
            $suiteClass = $this->suiteClass($config->suite);

            if ($app->bound($suiteClass)) {
                $artifact = SuiteSupport::makeSuite($app, $config->suite)->run(
                    $config,
                    fn (string $message) => $this->components->info($message),
                    $built['options'],
                );
            } else {
                $artifact = $this->runInProductionParitySubprocess($app, $config, $storeRaw);
            }
        } catch (Throwable $e) {
            $this->components->error(sprintf(
                '%s (%s) failed: %s',
                $config->suite->label(),
                $config->driver->label(),
                $e->getMessage(),
            ));

            return self::FAILURE;
        }

        $markdown = $markdownRenderer->renderRun($artifact);
        $reportPath = $writer->writeRun($artifact, $markdown);

        $this->newLine();
        $this->line(rtrim($markdownRenderer->renderTerminalRun($artifact)));
        $this->newLine();
        $this->line('Report: '.$reportPath);

        return $artifact->verification->passed() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Build the production-parity PHP CLI subprocess command and environment overrides for a suite run.
     *
     * @return array{command: list<string>, env: array<string, string>}
     */
    public function buildSubprocessSpec(
        Application $app,
        RunConfig $config,
        string $storeRaw,
        string $tempFile,
    ): array {
        $command = [
            PHP_BINARY,
            ...EnvironmentInspector::phpCliFlags($config->opcacheCli, $config->jit),
            $app->basePath('artisan'),
            'benchmark:_slot',
            $config->suite->value,
            '--driver='.$config->driver->value,
            '--store='.strtolower(trim($storeRaw)),
            '--output-json='.$tempFile,
            '--no-interaction',
        ];

        if ($config->quick) {
            $command[] = '--quick';
        }

        if ($config->label !== null && $config->label !== '') {
            $command[] = '--label='.$config->label;
        }

        $env = EnvironmentInspector::environmentOverrides(
            redisClient: $config->redisClient,
            cacheStore: $config->cacheStore,
        );

        return [
            'command' => $command,
            'env' => $env,
        ];
    }

    private function runInProductionParitySubprocess(
        Application $app,
        RunConfig $config,
        string $storeRaw,
    ): RunArtifact {
        $tempFile = rtrim(sys_get_temp_dir(), '/').'/spoolrail-bench-run-'.bin2hex(random_bytes(6)).'.json';
        $spec = $this->buildSubprocessSpec($app, $config, $storeRaw, $tempFile);

        $process = new Process(
            $spec['command'],
            $app->basePath(),
            $spec['env'],
            timeout: null,
        );

        try {
            $process->run(function (string $_type, string $buffer): void {
                $this->output->write($buffer);
            });

            if (! is_readable($tempFile)) {
                throw new RuntimeException(sprintf(
                    'Benchmark subprocess failed (exit %s) without writing run output.',
                    (string) ($process->getExitCode() ?? 'null'),
                ));
            }

            $raw = file_get_contents($tempFile);
            if (! is_string($raw)) {
                throw new RuntimeException("Could not read temporary benchmark output [{$tempFile}].");
            }

            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new RuntimeException('Temporary benchmark output did not decode to an array.');
            }

            /** @var array<string, mixed> $decoded */
            return RunArtifact::fromSlotArray($decoded, $config);
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * @return class-string
     */
    private function suiteClass(Suite $suite): string
    {
        return match ($suite) {
            Suite::Throughput => ThroughputSuite::class,
            Suite::Runtime => RuntimeSuite::class,
            Suite::Resources => ResourcesSuite::class,
            Suite::Memory => MemorySuite::class,
            Suite::Outbox => OutboxSuite::class,
        };
    }
}
