<?php

declare(strict_types=1);

namespace App\Benchmarks\Reporting;

use App\Benchmarks\Core\ComparisonArtifact;
use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\RunArtifact;
use App\Benchmarks\Core\RunConfig;
use App\Benchmarks\Stats\MetricComparison;
use App\Benchmarks\Stats\Verdict;

class MarkdownReportRenderer
{
    public function renderRun(RunArtifact $artifact): string
    {
        [$primary, $secondary] = $this->partitionSummaryMetrics($artifact->summary);
        $singleRun = $artifact->quick || count($artifact->runs) <= 1;

        $lines = $this->buildRunTopLines($artifact, $primary, $singleRun);

        $details = $this->buildRunDetailsLines($artifact, $secondary, $singleRun);
        if ($details !== []) {
            $lines[] = '<details>';
            $lines[] = '<summary>Details</summary>';
            $lines[] = '';
            $lines = [...$lines, ...$details];
            $lines[] = '</details>';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    public function renderTerminalRun(RunArtifact $artifact): string
    {
        [$primary] = $this->partitionSummaryMetrics($artifact->summary);
        $singleRun = $artifact->quick || count($artifact->runs) <= 1;

        return rtrim(implode("\n", $this->buildRunTopLines($artifact, $primary, $singleRun)))."\n";
    }

    public function renderComparison(ComparisonArtifact $artifact): string
    {
        [$primary, $secondary] = $this->partitionComparisonMetrics($artifact);

        $lines = $this->buildComparisonTopLines($artifact, $primary);

        $details = $this->buildComparisonDetailsLines($artifact, $secondary);
        if ($details !== []) {
            $lines[] = '<details>';
            $lines[] = '<summary>Details</summary>';
            $lines[] = '';
            $lines = [...$lines, ...$details];
            $lines[] = '</details>';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    public function renderTerminalComparison(ComparisonArtifact $artifact): string
    {
        [$primary] = $this->partitionComparisonMetrics($artifact);

        return rtrim(implode("\n", $this->buildComparisonTopLines($artifact, $primary)))."\n";
    }

    /**
     * Format the /benchmark-compliant verdict lead line for a comparison artifact.
     */
    public function formatComparisonLeadLine(ComparisonArtifact $artifact): string
    {
        $primary = $artifact->metrics[0] ?? null;
        $orderWord = $this->isInterleavedOrder($artifact->interleavedOrder) ? 'interleaved' : 'sequential';

        if ($primary === null) {
            $reasons = $artifact->inconclusiveReasons !== []
                ? implode(', ', $artifact->inconclusiveReasons)
                : 'no metrics recorded';

            return sprintf('Inconclusive: %s.', $reasons);
        }

        $unit = MetricCatalog::displayUnit($primary->unit);

        $core = sprintf(
            '%s %s -> %s %s (%s %s, %s), median of %d %s runs per side (base %s to %s %s, candidate %s to %s %s, p = %.4f)',
            MetricCatalog::label($primary->metric),
            $this->formatNumber($primary->base->median),
            $this->formatNumber($primary->candidate->median),
            $unit,
            $this->formatSignedNumber($primary->absoluteDelta),
            $unit,
            $this->formatSignedPercent($primary->percentDelta),
            $artifact->runsPerSide,
            $orderWord,
            $this->formatNumber($primary->base->min),
            $this->formatNumber($primary->base->max),
            $unit,
            $this->formatNumber($primary->candidate->min),
            $this->formatNumber($primary->candidate->max),
            $unit,
            $primary->pValue,
        );

        if ($artifact->verdict === Verdict::Inconclusive) {
            $reasons = $artifact->inconclusiveReasons !== []
                ? $artifact->inconclusiveReasons
                : $primary->inconclusiveReasons;
            $gapText = $reasons !== [] ? implode(', ', $reasons) : 'unspecified measurement gap';

            return sprintf('Inconclusive: %s. Gap: %s.', $core, $gapText);
        }

        $limiterClause = $artifact->limiterSummary !== null && $artifact->limiterSummary !== ''
            ? ', '.rtrim($artifact->limiterSummary, '.')
            : '';

        return sprintf('%s: %s%s.', $artifact->verdict->label(), $core, $limiterClause);
    }

    /**
     * Format a single plain-English limiter line from a structured limiter profile.
     *
     * @param  array<string, mixed>  $limiterProfile
     */
    public function formatLimiterSummary(array $limiterProfile): ?string
    {
        $parts = [];

        if (isset($limiterProfile['cpu_shares']) && is_array($limiterProfile['cpu_shares'])) {
            $actors = $limiterProfile['cpu_shares']['actors'] ?? null;

            if (is_array($actors) && $actors !== []) {
                $shares = [];
                foreach ($actors as $actor => $stats) {
                    if (! is_array($stats)) {
                        continue;
                    }
                    $share = isset($stats['share_percent']) && (is_int($stats['share_percent']) || is_float($stats['share_percent']))
                        ? (float) $stats['share_percent']
                        : 0.0;
                    if ($share <= 0.0) {
                        continue;
                    }
                    $shares[] = sprintf('%s %.0f%%', str_replace('_', ' ', (string) $actor), $share);
                }

                if ($shares !== []) {
                    $parts[] = 'CPU '.implode(', ', array_slice($shares, 0, 4));
                }
            }
        }

        $redis = $limiterProfile['redis_commandstats'] ?? ($limiterProfile['redis'] ?? null);
        if (is_array($redis) && isset($redis['total_calls']) && is_int($redis['total_calls']) && $redis['total_calls'] > 0) {
            $totalUsec = $redis['total_usec'] ?? 0;
            $serverMs = is_int($totalUsec) || is_float($totalUsec) ? ((float) $totalUsec) / 1_000.0 : 0.0;
            $parts[] = sprintf('Redis %s commands (%.1f ms server CPU)', number_format($redis['total_calls']), $serverMs);
        }

        $mysql = $limiterProfile['mysql'] ?? null;
        if (is_array($mysql)) {
            $mysqlVars = isset($mysql['mysql_variables']) && is_array($mysql['mysql_variables'])
                ? $mysql['mysql_variables']
                : $mysql;

            $mysqlParts = [];
            if (isset($mysqlVars['innodb_flush_log_at_trx_commit']) && is_scalar($mysqlVars['innodb_flush_log_at_trx_commit'])) {
                $mysqlParts[] = 'innodb_flush='.$mysqlVars['innodb_flush_log_at_trx_commit'];
            }
            if (isset($mysqlVars['sync_binlog']) && is_scalar($mysqlVars['sync_binlog'])) {
                $mysqlParts[] = 'sync_binlog='.$mysqlVars['sync_binlog'];
            }
            if (isset($mysql['explains']) && is_array($mysql['explains']) && $mysql['explains'] !== []) {
                $explainCount = count($mysql['explains']);
                $mysqlParts[] = sprintf('%d EXPLAIN %s', $explainCount, $explainCount === 1 ? 'plan' : 'plans');
            }
            if ($mysqlParts !== []) {
                $parts[] = 'MySQL ('.implode(', ', $mysqlParts).')';
            }
        }

        if ($parts !== []) {
            return implode(', ', $parts).'.';
        }

        if (isset($limiterProfile['summary']) && is_string($limiterProfile['summary']) && trim($limiterProfile['summary']) !== '') {
            return rtrim(trim($limiterProfile['summary']), '.').'.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $primary
     * @return list<string>
     */
    private function buildRunTopLines(RunArtifact $artifact, array $primary, bool $singleRun): array
    {
        $title = sprintf('# %s (%s)', $artifact->suite->label(), $artifact->driver->label());
        if ($artifact->label !== null && $artifact->label !== '') {
            $title .= ' - '.$artifact->label;
        }

        $runCount = count($artifact->runs);
        $runTag = $artifact->quick
            ? '1-run quick check'
            : sprintf('%d %s', $runCount, $runCount === 1 ? 'run' : 'runs');

        $lines = [
            $title,
            '',
            $this->scopeQuote($artifact->driver, $artifact->scopeStatement, $runTag),
            '',
        ];

        if ($primary !== []) {
            $lines = [...$lines, ...$this->renderSummaryTable($primary, $singleRun), ''];
        }

        if ($artifact->limiterProfile !== null && $artifact->limiterProfile !== []) {
            $limiterLine = $this->formatLimiterSummary($artifact->limiterProfile);
            if ($limiterLine !== null) {
                $lines[] = '**Limiter:** '.$limiterLine;
                $lines[] = '';
            }
        }

        $lines[] = $this->formatChecksLine($artifact);
        $lines[] = '';

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $secondary
     * @return list<string>
     */
    private function buildRunDetailsLines(RunArtifact $artifact, array $secondary, bool $singleRun): array
    {
        $lines = [];

        if ($secondary !== []) {
            $lines = [...$lines, ...$this->renderSummaryTable($secondary, $singleRun), ''];
        }

        if ($artifact->notes !== []) {
            foreach ($artifact->notes as $note) {
                $lines[] = '- '.$note;
            }
            $lines[] = '';
        }

        $envLines = $this->renderEnvironmentList($artifact->environment, $artifact->config);
        if ($envLines !== []) {
            $lines = [...$lines, ...$envLines, ''];
        }

        return $lines;
    }

    /**
     * @param  list<MetricComparison>  $primary
     * @return list<string>
     */
    private function buildComparisonTopLines(ComparisonArtifact $artifact, array $primary): array
    {
        $orderWord = $this->isInterleavedOrder($artifact->interleavedOrder) ? 'interleaved' : 'sequential';
        $runTag = sprintf('%d %s runs per side', $artifact->runsPerSide, $orderWord);

        $lines = [
            sprintf(
                '# %s Comparison (%s): %s -> %s',
                $artifact->suite->label(),
                $artifact->driver->label(),
                $artifact->baseRef,
                $artifact->candidateRef,
            ),
            '',
            '**'.$this->formatComparisonLeadLine($artifact).'**',
            '',
            $this->scopeQuote($artifact->driver, $artifact->scopeStatement, $runTag),
            '',
        ];

        if ($primary !== []) {
            $lines = [...$lines, ...$this->renderComparisonTable($primary), ''];
        }

        if ($artifact->limiterSummary !== null && $artifact->limiterSummary !== '') {
            $lines[] = '**Limiter:** '.rtrim($artifact->limiterSummary, '.').'.';
            $lines[] = '';
        }

        if ($artifact->inconclusiveReasons !== []) {
            $lines[] = '**Checks:** Failed: '.implode(', ', $artifact->inconclusiveReasons).'.';
        } else {
            $lines[] = sprintf('**Checks:** Passed (%d %s runs per side).', $artifact->runsPerSide, $orderWord);
        }
        $lines[] = '';

        return $lines;
    }

    /**
     * @param  list<MetricComparison>  $secondary
     * @return list<string>
     */
    private function buildComparisonDetailsLines(ComparisonArtifact $artifact, array $secondary): array
    {
        $lines = [];

        if ($secondary !== []) {
            $lines = [...$lines, ...$this->renderComparisonTable($secondary), ''];
        }

        if ($artifact->inconclusiveReasons !== []) {
            $lines[] = '**Inconclusive gaps:** '.implode(', ', $artifact->inconclusiveReasons).'.';
            $lines[] = '';
        }

        $envLines = $this->renderEnvironmentList($artifact->environment, $artifact->config);
        if ($envLines !== []) {
            $lines = [...$lines, ...$envLines, ''];
        }

        return $lines;
    }

    private function scopeQuote(Driver $driver, string $scopeStatement, string $runTag): string
    {
        $scope = rtrim(trim($scopeStatement), '.');

        if ($scope === '') {
            if ($driver->isEmulator()) {
                $emulatorName = $driver === Driver::SnsSqs ? 'MiniStack' : 'Google Pub/Sub';
                $scope = sprintf(
                    'Local %s emulator. Client overhead only (no cloud network latency, TLS, auth, disk persistence, or throttling)',
                    $emulatorName,
                );
            } else {
                $scope = sprintf('Local %s benchmark', $driver->label());
            }
        }

        return sprintf('> %s (%s).', $scope, $runTag);
    }

    private function formatChecksLine(RunArtifact $artifact): string
    {
        $gates = $artifact->verification->gates;
        $total = count($gates);

        if ($total === 0) {
            return '**Checks:** None recorded.';
        }

        if ($artifact->verification->allPassed()) {
            return sprintf('**Checks:** Passed (%d/%d).', $total, $total);
        }

        $flagged = [];
        foreach ($gates as $gate) {
            if ($gate->passed) {
                continue;
            }

            $flagged[] = $gate->detail !== ''
                ? rtrim($gate->detail, '.')
                : $this->humanizeGateName($gate->name);
        }

        $flagged = array_values(array_unique($flagged));
        $prefix = $artifact->verification->passed() ? 'Passed with warnings' : 'Failed';

        return sprintf('**Checks:** %s: %s.', $prefix, implode(', ', $flagged));
    }

    private function humanizeGateName(string $name): string
    {
        $stripped = preg_replace('/^(?:run\d+\.)?(?:(?:classic|quorum)\.)?(?:\d+(?:B|KiB|MiB)\.)?(?:p\d+\.)?(?:subs_\d+\.)?/', '', $name) ?? $name;
        $cleaned = str_replace(['.', '_'], ' ', trim($stripped));

        return $cleaned !== '' ? $cleaned : $name;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @return list<string>
     */
    private function renderSummaryTable(array $metrics, bool $singleRun): array
    {
        if ($singleRun) {
            $lines = [
                '| Metric | Value |',
                '| --- | --- |',
            ];

            foreach ($metrics as $key => $entry) {
                [$median] = $this->extractSummaryValues($key, $entry);
                $lines[] = sprintf('| %s | %s |', MetricCatalog::label($key), $median);
            }

            return $lines;
        }

        $lines = [
            '| Metric | Median | Range |',
            '| --- | --- | --- |',
        ];

        foreach ($metrics as $key => $entry) {
            [$median, $range] = $this->extractSummaryValues($key, $entry);
            $lines[] = sprintf('| %s | %s | %s |', MetricCatalog::label($key), $median, $range);
        }

        return $lines;
    }

    /**
     * @param  list<MetricComparison>  $comparisons
     * @return list<string>
     */
    private function renderComparisonTable(array $comparisons): array
    {
        $lines = [
            '| Metric | Base | Candidate | Delta | p-value | Verdict |',
            '| --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($comparisons as $comparison) {
            $unit = MetricCatalog::displayUnit($comparison->unit);

            $lines[] = sprintf(
                '| %s | %s %s | %s %s | %s (%s) | %.4f | %s |',
                MetricCatalog::label($comparison->metric),
                $this->formatNumber($comparison->base->median),
                $unit,
                $this->formatNumber($comparison->candidate->median),
                $unit,
                $this->formatSignedNumber($comparison->absoluteDelta),
                $this->formatSignedPercent($comparison->percentDelta),
                $comparison->pValue,
                $comparison->verdict->label(),
            );
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $environment
     * @return list<string>
     */
    private function renderEnvironmentList(array $environment, RunConfig $config): array
    {
        $lines = [];

        if (isset($environment['spoolrail_git_sha']) && is_string($environment['spoolrail_git_sha'])) {
            $dirty = ($environment['spoolrail_git_dirty'] ?? false) === true ? ' (dirty)' : '';
            $lines[] = sprintf('- **Spoolrail:** `%s`%s', $environment['spoolrail_git_sha'], $dirty);
        }

        if (isset($environment['php_version']) && is_string($environment['php_version'])) {
            $opcache = $config->opcacheCli ? 'on' : 'off';
            $jit = $config->jit !== '' ? $config->jit : 'disable';
            $lines[] = sprintf('- **PHP:** %s (OPcache CLI %s, JIT %s)', $environment['php_version'], $opcache, $jit);
        }

        $storeDesc = $config->cacheStore === 'database' ? 'mysql' : "redis ({$config->redisClient})";
        $lines[] = '- **Store:** '.$storeDesc;

        if (isset($environment['docker_images']) && is_array($environment['docker_images']) && $environment['docker_images'] !== []) {
            $tags = [];
            foreach ($environment['docker_images'] as $image) {
                if (is_array($image) && isset($image['tag']) && is_string($image['tag'])) {
                    $tags[] = $image['tag'];
                }
            }
            $uniqueTags = array_values(array_unique($tags));
            if ($uniqueTags !== []) {
                $lines[] = '- **Images:** '.implode(', ', $uniqueTags);
            }
        }

        $hostParts = [];
        if (isset($environment['cpu_cores']) && is_int($environment['cpu_cores'])) {
            $hostParts[] = sprintf('%d cores', $environment['cpu_cores']);
        }
        $preLoad = $environment['load_average_pre'] ?? null;
        $postLoad = $environment['load_average_post'] ?? null;
        if (is_array($preLoad) && isset($preLoad[0]) && (is_int($preLoad[0]) || is_float($preLoad[0]))) {
            $pre = number_format((float) $preLoad[0], 2);
            if (is_array($postLoad) && isset($postLoad[0]) && (is_int($postLoad[0]) || is_float($postLoad[0]))) {
                $hostParts[] = sprintf('load %s -> %s', $pre, number_format((float) $postLoad[0], 2));
            } else {
                $hostParts[] = sprintf('load %s', $pre);
            }
        }
        if ($hostParts !== []) {
            $lines[] = '- **Host:** '.implode(', ', $hostParts);
        }

        return $lines;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function partitionSummaryMetrics(array $summary): array
    {
        $primary = [];
        $secondary = [];

        foreach ($summary as $key => $entry) {
            $isPrimary = ! is_array($entry) || ! isset($entry['primary']) || $entry['primary'] !== false;

            if ($isPrimary) {
                $primary[$key] = $entry;
            } else {
                $secondary[$key] = $entry;
            }
        }

        return [$primary, $secondary];
    }

    /**
     * @return array{0: list<MetricComparison>, 1: list<MetricComparison>}
     */
    private function partitionComparisonMetrics(ComparisonArtifact $artifact): array
    {
        $firstRunMetrics = isset($artifact->baseRuns[0]['metrics']) && is_array($artifact->baseRuns[0]['metrics'])
            ? $artifact->baseRuns[0]['metrics']
            : [];

        $primary = [];
        $secondary = [];

        foreach ($artifact->metrics as $comparison) {
            $entry = $firstRunMetrics[$comparison->metric] ?? null;
            $isPrimary = ! is_array($entry) || ! isset($entry['primary']) || $entry['primary'] !== false;

            if ($isPrimary) {
                $primary[] = $comparison;
            } else {
                $secondary[] = $comparison;
            }
        }

        return [$primary, $secondary];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function extractSummaryValues(string $key, mixed $entry): array
    {
        if (is_array($entry)
            && isset($entry['median'], $entry['min'], $entry['max'])
            && (is_int($entry['median']) || is_float($entry['median']))
            && (is_int($entry['min']) || is_float($entry['min']))
            && (is_int($entry['max']) || is_float($entry['max']))
        ) {
            $rawUnit = isset($entry['unit']) && is_string($entry['unit']) && $entry['unit'] !== ''
                ? $entry['unit']
                : MetricCatalog::unit($key);
            $unit = MetricCatalog::displayUnit($rawUnit);
            $unitSuffix = $unit !== '' ? ' '.$unit : '';

            $medianText = $this->formatNumber((float) $entry['median']).$unitSuffix;
            $rangeText = sprintf(
                '%s to %s',
                $this->formatNumber((float) $entry['min']),
                $this->formatNumber((float) $entry['max']),
            );

            return [$medianText, $rangeText];
        }

        if (is_int($entry) || is_float($entry)) {
            $unit = MetricCatalog::unit($key);
            $unitSuffix = $unit !== '' ? ' '.$unit : '';
            $formatted = $this->formatNumber((float) $entry);

            return [$formatted.$unitSuffix, $formatted];
        }

        if (is_string($entry)) {
            return [$entry, '-'];
        }

        return ['n/a', '-'];
    }

    /**
     * @param  list<string>  $order
     */
    private function isInterleavedOrder(array $order): bool
    {
        if (count($order) < 4) {
            return false;
        }

        $switches = 0;
        for ($i = 1, $len = count($order); $i < $len; $i++) {
            if ($order[$i] !== $order[$i - 1]) {
                $switches++;
            }
        }

        return $switches >= 2;
    }

    private function formatNumber(float $value): string
    {
        if (abs($value) >= 1_000.0) {
            return number_format($value, 0, '.', ',');
        }

        if (abs($value) >= 100.0) {
            return number_format($value, 1, '.', ',');
        }

        if (abs($value) >= 1.0) {
            return number_format($value, 2, '.', ',');
        }

        return number_format($value, 3, '.', ',');
    }

    private function formatSignedNumber(float $value): string
    {
        $prefix = $value > 0.0 ? '+' : '';

        return $prefix.$this->formatNumber($value);
    }

    private function formatSignedPercent(float $value): string
    {
        $prefix = $value > 0.0 ? '+' : '';

        return sprintf('%s%.1f%%', $prefix, $value);
    }
}
