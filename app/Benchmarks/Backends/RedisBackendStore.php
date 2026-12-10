<?php

declare(strict_types=1);

namespace App\Benchmarks\Backends;

use App\Benchmarks\Core\VerificationGate;
use App\Benchmarks\Environment\EnvironmentInspector;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;
use InvalidArgumentException;
use Redis;
use RuntimeException;

class RedisBackendStore implements BackendStore
{
    private const string COMPLETION_OWNER = 'spoolrail:completed';

    private const string DEFAULT_LOCK_PREFIX = 'spoolrail:handoff:';

    private const int SCAN_BATCH_SIZE = 500;

    public function __construct(
        private readonly RedisManager $redis,
        private readonly Repository $config,
        private readonly string $redisClient = 'phpredis',
    ) {}

    public static function forClient(Application $app, Repository $config, string $redisClient): self
    {
        return new self(self::makeRedisManager($app, $config, $redisClient), $config, $redisClient);
    }

    public static function makeRedisManager(Application $app, Repository $config, string $redisClient): RedisManager
    {
        if (! in_array($redisClient, ['phpredis', 'predis'], true)) {
            throw new InvalidArgumentException("Unsupported Redis client [$redisClient]. Expected phpredis or predis.");
        }

        $redisConfig = $config->get('database.redis', []);

        if (! is_array($redisConfig)) {
            $redisConfig = [];
        }

        $redisConfig['client'] = $redisClient;

        return new RedisManager($app, $redisClient, $redisConfig);
    }

    public function reset(): void
    {
        $this->queueConnection()->command('flushdb');
        $this->cacheConnection()->command('flushdb');
        $this->resetCommandStats($this->cacheConnection());
    }

    public function queueLength(string $queue): int
    {
        $length = $this->queueConnection()->command('llen', ["queues:$queue"]);

        if (! is_int($length) && ! is_numeric($length)) {
            throw new RuntimeException("Redis returned an invalid queue length for [$queue].");
        }

        return (int) $length;
    }

    public function verifyHandoffLocks(int $expectedCount, string $prefix): VerificationGate
    {
        $connection = $this->cacheConnection();
        $redisPrefix = $this->redisPrefix($connection);
        $logicalPrefix = $this->logicalLockPrefix($prefix);
        $scanPattern = "{$redisPrefix}{$logicalPrefix}*";

        $fullKeys = $this->scanKeys($connection, $scanPattern);
        $uniqueKeys = array_values(array_unique($fullKeys));

        $records = [];

        foreach ($uniqueKeys as $fullKey) {
            $logicalKey = self::stripRedisPrefix($fullKey, $redisPrefix);
            $owner = $connection->command('get', [$logicalKey]);
            $ttl = $connection->command('ttl', [$logicalKey]);

            $records[$logicalKey] = [
                'owner' => is_string($owner) ? $owner : null,
                'ttl' => is_int($ttl) || is_numeric($ttl) ? (int) $ttl : -2,
            ];
        }

        return self::evaluateLockRecords($records, $expectedCount);
    }

    /**
     * @return array<string, mixed>
     */
    public function collectLimiterProfile(): array
    {
        $raw = $this->cacheConnection()->command('info', ['commandstats']);
        $normalized = self::normalizeCommandStatsInfo($raw);
        $commands = EnvironmentInspector::parseRedisCommandStats($normalized);

        $totalCalls = 0;
        $totalUsec = 0;

        foreach ($commands as $stats) {
            $totalCalls += $stats['calls'];
            $totalUsec += $stats['usec'];
        }

        return [
            'backend' => 'redis',
            'client' => $this->redisClient,
            'total_calls' => $totalCalls,
            'total_usec' => $totalUsec,
            'commands' => $commands,
        ];
    }

    /**
     * Normalize `INFO commandstats` responses from both phpredis (flat key=>val array)
     * and predis (nested array or raw INFO string) into canonical text lines.
     */
    public static function normalizeCommandStatsInfo(mixed $raw): string
    {
        if (is_string($raw)) {
            return $raw;
        }

        if (! is_array($raw)) {
            return '';
        }

        $entries = $raw;

        if (isset($raw['Commandstats']) && is_array($raw['Commandstats'])) {
            $entries = $raw['Commandstats'];
        } elseif (isset($raw['commandstats']) && is_array($raw['commandstats'])) {
            $entries = $raw['commandstats'];
        }

        $lines = [];

        foreach ($entries as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            $statKey = str_starts_with(strtolower($key), 'cmdstat_') ? $key : "cmdstat_$key";

            if (is_string($value)) {
                $lines[] = "$statKey:$value";

                continue;
            }

            if (is_array($value)) {
                $parts = [];

                foreach ($value as $metric => $metricValue) {
                    if (is_string($metric) && (is_string($metricValue) || is_int($metricValue) || is_float($metricValue))) {
                        $parts[] = "$metric=$metricValue";
                    }
                }

                if ($parts !== []) {
                    $lines[] = "$statKey:".implode(',', $parts);
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Evaluate scanned lock key records against Spoolrail's completion-lock invariants.
     *
     * @param  array<string, array{owner: string|null, ttl: int}>  $records
     */
    public static function evaluateLockRecords(array $records, int $expectedCount): VerificationGate
    {
        $strayAttempts = 0;
        $wrongOwners = 0;
        $invalidTtls = 0;

        foreach ($records as $key => $record) {
            if (str_ends_with($key, ':attempt')) {
                $strayAttempts++;

                continue;
            }

            if ($record['owner'] !== self::COMPLETION_OWNER) {
                $wrongOwners++;
            }

            if ($record['ttl'] <= 0) {
                $invalidTtls++;
            }
        }

        $completedKeys = count($records) - $strayAttempts;
        $failures = [];

        if ($strayAttempts > 0) {
            $failures[] = "$strayAttempts stray :attempt key(s) present";
        }

        if ($completedKeys !== $expectedCount) {
            $failures[] = "expected $expectedCount completion lock(s), found $completedKeys";
        }

        if ($wrongOwners > 0) {
            $failures[] = "$wrongOwners lock(s) missing owner [".self::COMPLETION_OWNER.']';
        }

        if ($invalidTtls > 0) {
            $failures[] = "$invalidTtls lock(s) without positive TTL";
        }

        if ($failures !== []) {
            return VerificationGate::fail('handoff_locks', implode('; ', $failures));
        }

        return VerificationGate::pass(
            'handoff_locks',
            "Verified $completedKeys Redis completion lock(s) with valid owner and positive TTL.",
        );
    }

    public static function stripRedisPrefix(string $fullKey, string $redisPrefix): string
    {
        if ($redisPrefix !== '' && str_starts_with($fullKey, $redisPrefix)) {
            return substr($fullKey, strlen($redisPrefix));
        }

        return $fullKey;
    }

    /**
     * Scan matching keys safely across both phpredis (`OPT_SCAN => SCAN_RETRY`) and predis.
     *
     * @return list<string>
     */
    private function scanKeys(Connection $connection, string $pattern): array
    {
        if ($connection instanceof PhpRedisConnection) {
            return $this->scanPhpRedis($connection, $pattern);
        }

        return $this->scanPredis($connection, $pattern);
    }

    /**
     * @return list<string>
     */
    private function scanPhpRedis(PhpRedisConnection $connection, string $pattern): array
    {
        $client = $connection->client();

        if (! $client instanceof Redis) {
            throw new RuntimeException('Expected a PhpRedis client instance for Redis SCAN.');
        }

        $previousOption = $client->getOption(Redis::OPT_SCAN);
        $client->setOption(Redis::OPT_SCAN, Redis::SCAN_RETRY);

        $keys = [];
        $iterator = null;

        try {
            while (($batch = $client->scan($iterator, $pattern, self::SCAN_BATCH_SIZE)) !== false) {
                foreach ($batch as $key) {
                    $keys[] = $key;
                }
            }
        } finally {
            $client->setOption(
                Redis::OPT_SCAN,
                is_int($previousOption) ? $previousOption : Redis::SCAN_NORETRY,
            );
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function scanPredis(Connection $connection, string $pattern): array
    {
        $keys = [];
        $cursor = '0';

        do {
            $result = $connection->command('scan', [
                $cursor,
                [
                    'MATCH' => $pattern,
                    'COUNT' => self::SCAN_BATCH_SIZE,
                ],
            ]);

            if (! is_array($result) || count($result) < 2) {
                break;
            }

            $nextCursor = $result[0] ?? '0';
            $cursor = is_int($nextCursor) || is_string($nextCursor) ? (string) $nextCursor : '0';
            $batch = $result[1] ?? [];

            if (is_array($batch)) {
                foreach ($batch as $key) {
                    if (is_string($key)) {
                        $keys[] = $key;
                    }
                }
            }
        } while ($cursor !== '0');

        return $keys;
    }

    private function resetCommandStats(Connection $connection): void
    {
        if ($connection instanceof PhpRedisConnection) {
            $connection->executeRaw(['CONFIG', 'RESETSTAT']);

            return;
        }

        $connection->command('config', ['RESETSTAT']);
    }

    private function redisPrefix(Connection $connection): string
    {
        if ($connection instanceof PhpRedisConnection) {
            $client = $connection->client();

            if ($client instanceof Redis) {
                $prefix = $client->getOption(Redis::OPT_PREFIX);

                return is_string($prefix) ? $prefix : '';
            }
        }

        $configured = $this->config->get('database.redis.options.prefix', '');

        return is_string($configured) ? $configured : '';
    }

    private function logicalLockPrefix(string $prefix): string
    {
        $lockPrefix = $prefix !== '' ? $prefix : self::DEFAULT_LOCK_PREFIX;
        $cachePrefix = $this->config->get('cache.prefix', '');
        $cachePrefixString = is_string($cachePrefix) ? $cachePrefix : '';

        if ($cachePrefixString !== '' && ! str_starts_with($lockPrefix, $cachePrefixString)) {
            return $cachePrefixString.$lockPrefix;
        }

        return $lockPrefix;
    }

    private function queueConnection(): Connection
    {
        $connectionName = $this->config->get('queue.connections.redis.connection', 'default');

        return $this->redis->connection(is_string($connectionName) ? $connectionName : 'default');
    }

    private function cacheConnection(): Connection
    {
        $connectionName = $this->config->get('cache.stores.redis.lock_connection')
            ?? $this->config->get('cache.stores.redis.connection', 'cache');

        return $this->redis->connection(is_string($connectionName) ? $connectionName : 'cache');
    }
}
