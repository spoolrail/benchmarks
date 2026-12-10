<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Benchmarks\Comparison\ComparisonRunner;
use App\Benchmarks\Reporting\MarkdownReportRenderer;
use App\Benchmarks\Reporting\ReportWriter;
use App\Benchmarks\Stats\VerdictClassifier;
use App\Benchmarks\Suites\SuiteSupport;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;
use Throwable;

class BenchmarkCompareCommand extends Command
{
    protected $signature = 'benchmark:compare
        {suite=throughput : Suite to compare (throughput, runtime, resources, memory, outbox)}
        {--base=main : Base Spoolrail git ref or path}
        {--candidate= : Candidate git ref or path (defaults to installed Spoolrail checkout)}
        {--driver=rabbitmq : Driver to compare (rabbitmq, snssqs, pubsub)}
        {--store=redis : Handoff lock store (redis, mysql)}
        {--label= : Optional tag for the report title and filename}';

    protected $description = 'Run an interleaved A/B benchmark comparison between two Spoolrail refs or paths';

    public function handle(
        Application $app,
        Repository $configRepo,
        ReportWriter $writer,
        MarkdownReportRenderer $markdownRenderer,
        ComparisonRunner $runner,
    ): int {
        $suiteRaw = (string) $this->argument('suite');
        $baseRefRaw = is_string($this->option('base')) && trim($this->option('base')) !== ''
            ? trim($this->option('base'))
            : 'main';
        $candidateOption = $this->option('candidate');
        $resolvedInstalled = realpath($app->basePath('vendor/spoolrail/spoolrail'));
        $defaultCandidate = $resolvedInstalled !== false
            ? $resolvedInstalled
            : dirname($app->basePath()).'/spoolrail';
        $candidateRef = is_string($candidateOption) && trim($candidateOption) !== ''
            ? trim($candidateOption)
            : $defaultCandidate;
        $driverRaw = is_string($this->option('driver')) ? $this->option('driver') : 'rabbitmq';
        $storeRaw = is_string($this->option('store')) ? $this->option('store') : 'redis';
        $labelRaw = $this->option('label');
        $label = is_string($labelRaw) && trim($labelRaw) !== '' ? trim($labelRaw) : null;

        try {
            $built = SuiteSupport::buildRunConfig(
                configRepo: $configRepo,
                suiteRaw: $suiteRaw,
                driverRaw: $driverRaw,
                storeRaw: $storeRaw,
                quick: false,
                label: $label,
                profile: true,
            );
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::INVALID;
        }

        if ($built['config']->runs < VerdictClassifier::MIN_RUNS_PER_SIDE) {
            $this->components->error(sprintf(
                'Comparisons require at least %d interleaved runs per side (benchmarks.runs is %d).',
                VerdictClassifier::MIN_RUNS_PER_SIDE,
                $built['config']->runs,
            ));

            return self::INVALID;
        }

        try {
            $artifact = $runner->run(
                config: $built['config'],
                baseRef: $baseRefRaw,
                candidateRef: $candidateRef,
                progress: fn (string $message) => $this->components->info($message),
                options: $built['options'],
            );
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $markdown = $markdownRenderer->renderComparison($artifact);
        $reportPath = $writer->writeComparison($artifact, $markdown, $built['config']->label);

        $this->newLine();
        $this->line(rtrim($markdownRenderer->renderTerminalComparison($artifact)));
        $this->newLine();
        $this->line('Report: '.$reportPath);

        return self::SUCCESS;
    }
}
