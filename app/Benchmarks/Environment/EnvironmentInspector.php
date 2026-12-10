<?php

declare(strict_types=1);

namespace App\Benchmarks\Environment;

use Illuminate\Foundation\Application;
use Symfony\Component\Process\Process;

class EnvironmentInspector
{
    public const float DEFAULT_CORE_UTILIZATION_THRESHOLD = 0.70;

    public const float DEFAULT_SPIKE_CORE_FRACTION = 0.50;

    /**
     * Capture full host, runtime, repository, and Docker provenance.
     *
     * @param  list<string>  $containerNames
     * @param  array{0: float, 1: float, 2: float}|null  $preLoadAverage
     * @param  array{0: float, 1: float, 2: float}|null  $postLoadAverage
     * @return array<string, mixed>
     */
    public function capture(
        ?string $benchmarksPath = null,
        ?string $spoolrailPath = null,
        array $containerNames = [],
        ?array $preLoadAverage = null,
        ?array $postLoadAverage = null,
    ): array {
        $benchmarksDir = $benchmarksPath ?? dirname(__DIR__, 3);
        $spoolrailDir = $spoolrailPath ?? dirname($benchmarksDir).'/spoolrail';

        $benchmarksGit = $this->gitState($benchmarksDir);
        $spoolrailGit = $this->gitState($spoolrailDir);

        $extensions = get_loaded_extensions();
        sort($extensions, SORT_NATURAL | SORT_FLAG_CASE);

        $loadPre = $preLoadAverage ?? $this->loadAverage();

        return [
            'spoolrail_git_sha' => $spoolrailGit['sha'],
            'spoolrail_git_dirty' => $spoolrailGit['dirty'],
            'benchmarks_git_sha' => $benchmarksGit['sha'],
            'benchmarks_git_dirty' => $benchmarksGit['dirty'],
            'php_version' => PHP_VERSION,
            'opcache_enable_cli' => self::iniBool('opcache.enable_cli'),
            'opcache_jit' => (string) (ini_get('opcache.jit') ?: 'disable'),
            'extensions' => $extensions,
            'laravel_version' => Application::VERSION,
            'composer_autoload_optimized' => $this->isAutoloadOptimized($benchmarksDir),
            'os' => PHP_OS_FAMILY,
            'kernel' => php_uname('s').' '.php_uname('r'),
            'arch' => php_uname('m'),
            'cpu_cores' => $this->cpuCores(),
            'load_average_pre' => $loadPre,
            'load_average_post' => $postLoadAverage,
            'docker_images' => $this->dockerImages($containerNames),
            'parity_issues' => self::auditRuntime(),
        ];
    }

    /**
     * Read the system 1m/5m/15m load average.
     *
     * @return array{0: float, 1: float, 2: float}|null
     */
    public function loadAverage(): ?array
    {
        if (! function_exists('sys_getloadavg')) {
            return null;
        }

        $load = sys_getloadavg();

        if (! is_array($load)) {
            return null;
        }

        return [
            round((float) $load[0], 3),
            round((float) $load[1], 3),
            round((float) $load[2], 3),
        ];
    }

    public function cpuCores(): int
    {
        $command = match (PHP_OS_FAMILY) {
            'Darwin' => ['sysctl', '-n', 'hw.ncpu'],
            'Linux' => ['nproc'],
            default => null,
        };

        if ($command !== null) {
            $process = new Process($command);
            $process->setTimeout(5);
            $process->run();

            $output = trim($process->getOutput());

            if ($process->isSuccessful() && ctype_digit($output) && (int) $output > 0) {
                return (int) $output;
            }
        }

        return 1;
    }

    /**
     * Standardized PHP CLI INI flags for production-parity benchmark subprocesses.
     *
     * @return list<string>
     */
    public static function phpCliFlags(bool $opcacheCli = true, string $jit = 'disable'): array
    {
        if (! $opcacheCli) {
            return [
                '-d',
                'opcache.enable_cli=0',
                '-d',
                'opcache.jit=disable',
            ];
        }

        $flags = [
            '-d',
            'opcache.enable_cli=1',
            '-d',
            'opcache.jit='.$jit,
        ];

        if ($jit !== 'disable' && $jit !== 'off' && $jit !== '0') {
            $flags[] = '-d';
            $flags[] = 'opcache.jit_buffer_size=64M';
        }

        return $flags;
    }

    /**
     * Standardized environment variable overrides for production-parity benchmark subprocesses.
     *
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    public static function environmentOverrides(
        string $redisClient = 'phpredis',
        string $cacheStore = 'redis',
        array $extra = [],
    ): array {
        return array_merge([
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'REDIS_CLIENT' => $redisClient,
            'CACHE_STORE' => $cacheStore,
        ], $extra);
    }

    /**
     * Audit runtime configuration for deviations from production parity.
     *
     * @param  list<string>|null  $loadedExtensions
     * @return list<string>
     */
    public static function auditRuntime(
        ?bool $opcacheCli = null,
        ?string $appEnv = null,
        ?bool $appDebug = null,
        ?array $loadedExtensions = null,
        ?string $redisClient = null,
    ): array {
        $issues = [];

        $extensions = $loadedExtensions ?? get_loaded_extensions();
        $lowerExtensions = array_map(static fn (string $ext): string => strtolower($ext), $extensions);

        if (in_array('xdebug', $lowerExtensions, true)) {
            $issues[] = 'Xdebug extension is active in PHP CLI.';
        }

        if (in_array('pcov', $lowerExtensions, true)) {
            $issues[] = 'PCOV coverage extension is active in PHP CLI.';
        }

        $effectiveOpcacheCli = $opcacheCli ?? self::iniBool('opcache.enable_cli');
        if (! $effectiveOpcacheCli) {
            $issues[] = 'opcache.enable_cli is disabled.';
        }

        $effectiveAppEnv = $appEnv ?? (string) (getenv('APP_ENV') ?: 'production');
        if ($effectiveAppEnv !== 'production') {
            $issues[] = "APP_ENV is [$effectiveAppEnv] instead of [production].";
        }

        $effectiveAppDebug = $appDebug ?? self::isAppDebugEnabled();
        if ($effectiveAppDebug) {
            $issues[] = 'APP_DEBUG is enabled.';
        }

        $effectiveRedisClient = $redisClient ?? (string) (getenv('REDIS_CLIENT') ?: '');
        if ($effectiveRedisClient === 'predis' && in_array('redis', $lowerExtensions, true)) {
            $issues[] = 'REDIS_CLIENT is set to predis while ext-redis (phpredis) is installed.';
        }

        return $issues;
    }

    /**
     * Evaluate whether pre/post load averages indicate host contention relative to CPU core count.
     *
     * @param  array{0: float, 1: float, 2: float}  $preLoadAverage
     * @param  array{0: float, 1: float, 2: float}  $postLoadAverage
     * @return array{
     *     contended: bool,
     *     reasons: list<string>,
     *     pre_1m: float,
     *     post_1m: float,
     *     cpu_cores: int
     * }
     */
    public static function detectHostContention(
        int $cpuCores,
        array $preLoadAverage,
        array $postLoadAverage,
        float $coreUtilizationThreshold = self::DEFAULT_CORE_UTILIZATION_THRESHOLD,
        float $spikeCoreFraction = self::DEFAULT_SPIKE_CORE_FRACTION,
    ): array {
        $cores = max(1, $cpuCores);
        $pre1m = $preLoadAverage[0];
        $post1m = $postLoadAverage[0];
        $highLoadThreshold = $cores * $coreUtilizationThreshold;
        $spikeThreshold = max(2.0, $cores * $spikeCoreFraction);

        $reasons = [];

        if ($pre1m >= $highLoadThreshold) {
            $reasons[] = sprintf(
                'pre-run 1m load average %.2f exceeded %.0f%% of %d cores (threshold %.2f)',
                $pre1m,
                $coreUtilizationThreshold * 100.0,
                $cores,
                $highLoadThreshold,
            );
        }

        if ($post1m >= $highLoadThreshold) {
            $reasons[] = sprintf(
                'post-run 1m load average %.2f exceeded %.0f%% of %d cores (threshold %.2f)',
                $post1m,
                $coreUtilizationThreshold * 100.0,
                $cores,
                $highLoadThreshold,
            );
        }

        $delta = $post1m - $pre1m;
        if ($delta >= $spikeThreshold) {
            $reasons[] = sprintf(
                'mid-run 1m load average spiked by +%.2f (from %.2f to %.2f, threshold +%.2f)',
                $delta,
                $pre1m,
                $post1m,
                $spikeThreshold,
            );
        }

        return [
            'contended' => $reasons !== [],
            'reasons' => $reasons,
            'pre_1m' => $pre1m,
            'post_1m' => $post1m,
            'cpu_cores' => $cores,
        ];
    }

    /**
     * Parse Redis `INFO commandstats` output into a map keyed by command name.
     *
     * @return array<string, array{calls: int, usec: int, usec_per_call: float}>
     */
    public static function parseRedisCommandStats(string $infoOutput): array
    {
        $stats = [];

        foreach (preg_split('/\R/', $infoOutput) ?: [] as $line) {
            if (preg_match('/^cmdstat_([^:]+):calls=(\d+),usec=(\d+),usec_per_call=([\d.]+)/', trim($line), $matches) !== 1) {
                continue;
            }

            $stats[strtolower($matches[1])] = [
                'calls' => (int) $matches[2],
                'usec' => (int) $matches[3],
                'usec_per_call' => (float) $matches[4],
            ];
        }

        ksort($stats);

        return $stats;
    }

    /**
     * Compute the delta between two Redis `INFO commandstats` snapshots.
     *
     * @param  array<string, array{calls: int, usec: int, usec_per_call: float}>  $before
     * @param  array<string, array{calls: int, usec: int, usec_per_call: float}>  $after
     * @return array{
     *     total_calls: int,
     *     total_usec: int,
     *     commands: array<string, array{calls: int, usec: int, usec_per_call: float}>
     * }
     */
    public static function diffRedisCommandStats(array $before, array $after): array
    {
        $commands = [];
        $totalCalls = 0;
        $totalUsec = 0;

        foreach ($after as $command => $afterStats) {
            $beforeCalls = $before[$command]['calls'] ?? 0;
            $beforeUsec = $before[$command]['usec'] ?? 0;

            $deltaCalls = max(0, $afterStats['calls'] - $beforeCalls);
            $deltaUsec = max(0, $afterStats['usec'] - $beforeUsec);

            if ($deltaCalls === 0) {
                continue;
            }

            $commands[$command] = [
                'calls' => $deltaCalls,
                'usec' => $deltaUsec,
                'usec_per_call' => round($deltaUsec / $deltaCalls, 3),
            ];

            $totalCalls += $deltaCalls;
            $totalUsec += $deltaUsec;
        }

        uasort(
            $commands,
            static fn (array $left, array $right): int => $right['calls'] <=> $left['calls'],
        );

        return [
            'total_calls' => $totalCalls,
            'total_usec' => $totalUsec,
            'commands' => $commands,
        ];
    }

    /**
     * Format per-process and per-container CPU seconds into relative shares and identify the top consumer.
     *
     * @param  array<string, float>  $cpuSecondsByActor
     * @return array{
     *     total_cpu_seconds: float,
     *     dominant_actor: string|null,
     *     dominant_share_percent: float,
     *     actors: array<string, array{cpu_seconds: float, share_percent: float}>
     * }
     */
    public static function summarizeCpuShares(array $cpuSecondsByActor): array
    {
        $clean = [];
        foreach ($cpuSecondsByActor as $actor => $seconds) {
            $clean[$actor] = max(0.0, $seconds);
        }

        arsort($clean, SORT_NUMERIC);
        $total = array_sum($clean);

        $actors = [];
        $dominantActor = null;
        $dominantShare = 0.0;

        foreach ($clean as $actor => $seconds) {
            $share = $total > 0.0 ? round(($seconds / $total) * 100.0, 2) : 0.0;

            if ($dominantActor === null && $seconds > 0.0) {
                $dominantActor = $actor;
                $dominantShare = $share;
            }

            $actors[$actor] = [
                'cpu_seconds' => round($seconds, 4),
                'share_percent' => $share,
            ];
        }

        return [
            'total_cpu_seconds' => round($total, 4),
            'dominant_actor' => $dominantActor,
            'dominant_share_percent' => $dominantShare,
            'actors' => $actors,
        ];
    }

    /**
     * Combine CPU shares, Redis commandstats delta, and MySQL summary into a canonical LimiterProfile array.
     *
     * @param  array<string, float>  $cpuSecondsByActor
     * @param  array<string, mixed>|null  $redisDelta
     * @param  array<string, mixed>|null  $mysqlSummary
     * @return array<string, mixed>
     */
    public static function buildLimiterProfile(
        array $cpuSecondsByActor,
        ?array $redisDelta = null,
        ?array $mysqlSummary = null,
        ?string $summary = null,
    ): array {
        $cpu = self::summarizeCpuShares($cpuSecondsByActor);

        $derivedSummary = $summary;
        if ($derivedSummary === null && $cpu['dominant_actor'] !== null) {
            $derivedSummary = sprintf(
                'Dominant CPU consumer: %s (%.1f%% of %.3fs total CPU)',
                $cpu['dominant_actor'],
                $cpu['dominant_share_percent'],
                $cpu['total_cpu_seconds'],
            );
        }

        return array_filter([
            'summary' => $derivedSummary,
            'cpu_shares' => $cpu,
            'redis_commandstats' => $redisDelta,
            'mysql' => $mysqlSummary,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{sha: string|null, dirty: bool|null}
     */
    private function gitState(string $directory): array
    {
        if (! is_dir($directory)) {
            return ['sha' => null, 'dirty' => null];
        }

        $shaProcess = new Process(['git', 'rev-parse', '--short=12', 'HEAD'], $directory);
        $shaProcess->setTimeout(5);
        $shaProcess->run();

        if (! $shaProcess->isSuccessful()) {
            return ['sha' => null, 'dirty' => null];
        }

        $statusProcess = new Process(['git', 'status', '--porcelain'], $directory);
        $statusProcess->setTimeout(5);
        $statusProcess->run();

        return [
            'sha' => trim($shaProcess->getOutput()),
            'dirty' => $statusProcess->isSuccessful() ? trim($statusProcess->getOutput()) !== '' : null,
        ];
    }

    private function isAutoloadOptimized(string $benchmarksDir): bool
    {
        $classmapPath = $benchmarksDir.'/vendor/composer/autoload_classmap.php';

        if (! is_readable($classmapPath)) {
            return false;
        }

        $classmap = require $classmapPath;

        return is_array($classmap) && count($classmap) > 100;
    }

    /**
     * @param  list<string>  $containerNames
     * @return array<string, array{tag: string, id: string}>
     */
    private function dockerImages(array $containerNames): array
    {
        $images = [];

        foreach ($containerNames as $containerName) {
            $process = new Process([
                'docker',
                'inspect',
                '--format',
                "{{.Config.Image}}\t{{.Image}}",
                $containerName,
            ]);
            $process->setTimeout(5);
            $process->run();

            if (! $process->isSuccessful()) {
                continue;
            }

            $parts = explode("\t", trim($process->getOutput()));

            if (count($parts) === 2) {
                $images[$containerName] = [
                    'tag' => trim($parts[0]),
                    'id' => trim($parts[1]),
                ];
            }
        }

        return $images;
    }

    private static function iniBool(string $key): bool
    {
        $raw = ini_get($key);

        return is_string($raw) && in_array(strtolower($raw), ['1', 'on', 'true', 'yes'], true);
    }

    private static function isAppDebugEnabled(): bool
    {
        $raw = getenv('APP_DEBUG');

        if (! is_string($raw)) {
            return false;
        }

        return in_array(strtolower($raw), ['1', 'on', 'true', 'yes'], true);
    }
}
