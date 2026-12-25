<?php

declare(strict_types=1);

namespace App\Benchmarks\Backends;

use App\Benchmarks\Core\VerificationGate;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use Illuminate\Redis\RedisManager;
use RuntimeException;

class DatabaseBackendStore implements BackendStore
{
    private const string COMPLETION_OWNER = 'spoolrail:completed';

    private const string DEFAULT_LOCK_PREFIX = 'spoolrail:handoff:';

    private const string OUTBOX_TABLE = 'outbox_publications';

    private const string OUTBOX_LOCKS_TABLE = 'outbox_locks';

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly RedisManager $redis,
        private readonly Repository $config,
    ) {}

    public static function forClient(
        Application $app,
        DatabaseManager $database,
        Repository $config,
        string $redisClient,
    ): self {
        return new self(
            $database,
            RedisBackendStore::makeRedisManager($app, $config, $redisClient),
            $config,
        );
    }

    public function reset(): void
    {
        $this->ensureCacheTablesExist();

        $this->clearTable($this->cacheConnection(), $this->cacheTable());
        $this->clearTable($this->lockConnection(), $this->lockTable());
        $this->queueConnection()->command('flushdb');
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
        $fullPrefix = $this->fullKeyPrefix($prefix);
        $rows = $this->lockConnection()
            ->table($this->lockTable())
            ->where('key', 'like', "$fullPrefix%")
            ->get(['key', 'owner', 'expiration']);

        $now = time();
        $records = [];

        foreach ($rows as $row) {
            $key = $row->key ?? null;
            $owner = $row->owner ?? null;
            $expiration = $row->expiration ?? null;

            if (! is_string($key)) {
                continue;
            }

            $records[$key] = [
                'owner' => is_string($owner) ? $owner : null,
                'expiration' => is_int($expiration) || is_numeric($expiration) ? (int) $expiration : 0,
            ];
        }

        return self::evaluateLockRows($records, $expectedCount, $now);
    }

    /**
     * @return array<string, mixed>
     */
    public function collectLimiterProfile(): array
    {
        $connection = $this->lockConnection();
        $lockTable = $this->lockTable();
        $driverName = $connection->getDriverName();

        $sampleKey = $this->fullKeyPrefix(self::DEFAULT_LOCK_PREFIX).'00000000000000000000000000000000';
        $explains = $this->collectExplainPlans($connection, $driverName, $lockTable, $sampleKey);
        $mysqlVariables = $this->collectMysqlVariables($connection, $driverName);

        return [
            'backend' => 'database',
            'driver' => $driverName,
            'lock_table' => $lockTable,
            'mysql_variables' => $mysqlVariables,
            'explains' => $explains,
        ];
    }

    public function ensureOutboxTables(): void
    {
        $schema = $this->outboxConnection()->getSchemaBuilder();

        if (! $schema->hasTable(self::OUTBOX_TABLE)) {
            $schema->create(self::OUTBOX_TABLE, static function (Blueprint $table): void {
                $table->id();
                $table->string('connection');
                $table->string('topic', 251);
                $table->longText('message');
                $table->json('headers');
                $table->string('ordering_key', 128)->nullable();
                $table->string('last_error', 500)->nullable();
                $table->timestamps();

                $table->index(['connection', 'topic', 'id']);
            });
        }

        if (! $schema->hasTable(self::OUTBOX_LOCKS_TABLE)) {
            $schema->create(self::OUTBOX_LOCKS_TABLE, static function (Blueprint $table): void {
                $table->string('name', 64)->primary();
                $table->string('owner', 64)->nullable();
                $table->unsignedBigInteger('expires_at');
            });
        }
    }

    public function resetOutbox(): void
    {
        $this->ensureOutboxTables();
        $this->clearTable($this->outboxConnection(), self::OUTBOX_TABLE);
        $this->clearTable($this->outboxConnection(), self::OUTBOX_LOCKS_TABLE);
    }

    public function outboxRowCount(): int
    {
        return $this->outboxConnection()->table(self::OUTBOX_TABLE)->count();
    }

    /**
     * @return array<string, mixed>
     */
    public function collectOutboxLimiterProfile(): array
    {
        $this->ensureOutboxTables();

        $connection = $this->outboxConnection();
        $driverName = $connection->getDriverName();

        return [
            'backend' => 'database',
            'driver' => $driverName,
            'outbox_table' => self::OUTBOX_TABLE,
            'mysql_variables' => $this->collectMysqlVariables($connection, $driverName),
            'explains' => $this->collectOutboxExplainPlans($connection, $driverName),
        ];
    }

    /**
     * Evaluate queried database lock rows against Spoolrail's completion-lock invariants.
     *
     * @param  array<string, array{owner: string|null, expiration: int}>  $rows
     */
    public static function evaluateLockRows(array $rows, int $expectedCount, int $now): VerificationGate
    {
        $strayAttempts = 0;
        $wrongOwners = 0;
        $expired = 0;

        foreach ($rows as $key => $row) {
            if (str_ends_with($key, ':attempt')) {
                $strayAttempts++;

                continue;
            }

            if ($row['owner'] !== self::COMPLETION_OWNER) {
                $wrongOwners++;
            }

            if ($row['expiration'] <= $now) {
                $expired++;
            }
        }

        $completedRows = count($rows) - $strayAttempts;
        $failures = [];

        if ($strayAttempts > 0) {
            $failures[] = "$strayAttempts stray :attempt row(s) present";
        }

        if ($completedRows !== $expectedCount) {
            $failures[] = "expected $expectedCount completion lock row(s), found $completedRows";
        }

        if ($wrongOwners > 0) {
            $failures[] = "$wrongOwners lock row(s) missing owner [".self::COMPLETION_OWNER.']';
        }

        if ($expired > 0) {
            $failures[] = "$expired lock row(s) with non-future expiration";
        }

        if ($failures !== []) {
            return VerificationGate::fail('handoff_locks', implode('; ', $failures));
        }

        return VerificationGate::pass(
            'handoff_locks',
            "Verified $completedRows database completion lock row(s) with valid owner and future expiration.",
        );
    }

    private function clearTable(Connection $connection, string $table): void
    {
        if ($connection->getDriverName() === 'sqlite') {
            $connection->table($table)->delete();

            return;
        }

        $connection->table($table)->truncate();
    }

    private function ensureCacheTablesExist(): void
    {
        $cacheConnection = $this->cacheConnection();
        $cacheTable = $this->cacheTable();

        if (! $cacheConnection->getSchemaBuilder()->hasTable($cacheTable)) {
            $cacheConnection->getSchemaBuilder()->create($cacheTable, static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->bigInteger('expiration')->index();
            });
        }

        $lockConnection = $this->lockConnection();
        $lockTable = $this->lockTable();

        if (! $lockConnection->getSchemaBuilder()->hasTable($lockTable)) {
            $lockConnection->getSchemaBuilder()->create($lockTable, static function (Blueprint $table): void {
                $table->string('key')->primary();
                $table->string('owner');
                $table->bigInteger('expiration')->index();
            });
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectExplainPlans(
        Connection $connection,
        string $driverName,
        string $lockTable,
        string $sampleKey,
    ): array {
        $now = time();
        $future = $now + 600;
        $quotedTable = $driverName === 'mysql' || $driverName === 'mariadb'
            ? "`$lockTable`"
            : "\"$lockTable\"";
        $quotedKey = $driverName === 'mysql' || $driverName === 'mariadb'
            ? '`key`'
            : '"key"';

        $queries = [
            [
                'shape' => 'lock_lookup',
                'sql' => $driverName === 'sqlite'
                    ? "EXPLAIN QUERY PLAN SELECT owner FROM $quotedTable WHERE $quotedKey = ? AND expiration > ?"
                    : "EXPLAIN SELECT owner FROM $quotedTable WHERE $quotedKey = ? AND expiration > ?",
                'bindings' => [$sampleKey, $now],
            ],
        ];

        if ($driverName === 'mysql' || $driverName === 'mariadb') {
            $queries[] = [
                'shape' => 'lock_promote',
                'sql' => "EXPLAIN UPDATE $quotedTable SET owner = ?, expiration = ? WHERE $quotedKey = ?",
                'bindings' => [self::COMPLETION_OWNER, $future, $sampleKey],
            ];
            $queries[] = [
                'shape' => 'lock_insert',
                'sql' => "EXPLAIN INSERT INTO $quotedTable ($quotedKey, owner, expiration) VALUES (?, ?, ?)",
                'bindings' => [$sampleKey, self::COMPLETION_OWNER, $future],
            ];
        }

        $plans = [];

        foreach ($queries as $query) {
            $rows = $connection->select($query['sql'], $query['bindings']);
            $normalizedRows = [];

            foreach ($rows as $row) {
                $normalizedRows[] = is_object($row) ? get_object_vars($row) : (array) $row;
            }

            $plans[] = [
                'shape' => $query['shape'],
                'rows' => $normalizedRows,
            ];
        }

        return $plans;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectOutboxExplainPlans(Connection $connection, string $driverName): array
    {
        $table = self::OUTBOX_TABLE;
        $quotedTable = $driverName === 'mysql' || $driverName === 'mariadb'
            ? "`$table`"
            : "\"$table\"";
        $prefix = $driverName === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ';

        $queries = [
            [
                'shape' => 'outbox_next_head',
                'sql' => "{$prefix}SELECT id, last_error FROM $quotedTable WHERE connection = ? AND topic = ? AND id <= ? ORDER BY id ASC LIMIT 1",
                'bindings' => ['rabbitmq', 'benchmark-orders', 1_000_000],
            ],
            [
                'shape' => 'outbox_lanes',
                'sql' => "{$prefix}SELECT MIN(id) AS head_id, COUNT(*) AS backlog_size FROM $quotedTable WHERE id <= ? GROUP BY connection, topic",
                'bindings' => [1_000_000],
            ],
        ];

        if ($driverName === 'mysql' || $driverName === 'mariadb') {
            $queries[] = [
                'shape' => 'outbox_delete',
                'sql' => "EXPLAIN DELETE FROM $quotedTable WHERE id = ?",
                'bindings' => [1],
            ];
        }

        $plans = [];

        foreach ($queries as $query) {
            $rows = $connection->select($query['sql'], $query['bindings']);
            $normalizedRows = [];

            foreach ($rows as $row) {
                $normalizedRows[] = is_object($row) ? get_object_vars($row) : (array) $row;
            }

            $plans[] = [
                'shape' => $query['shape'],
                'rows' => $normalizedRows,
            ];
        }

        return $plans;
    }

    /**
     * @return array<string, string>
     */
    private function collectMysqlVariables(Connection $connection, string $driverName): array
    {
        if ($driverName !== 'mysql' && $driverName !== 'mariadb') {
            return [];
        }

        $rows = $connection->select(
            "SHOW VARIABLES WHERE Variable_name IN ('innodb_flush_log_at_trx_commit', 'sync_binlog', 'version')",
        );

        $variables = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $vars = get_object_vars($row);
            $name = $vars['Variable_name'] ?? $vars['variable_name'] ?? null;
            $value = $vars['Value'] ?? $vars['value'] ?? null;

            if (is_string($name) && (is_string($value) || is_int($value) || is_float($value))) {
                $variables[$name] = (string) $value;
            }
        }

        ksort($variables);

        return $variables;
    }

    private function fullKeyPrefix(string $prefix): string
    {
        $lockPrefix = $prefix !== '' ? $prefix : self::DEFAULT_LOCK_PREFIX;
        $cachePrefix = $this->config->get('cache.prefix', '');
        $cachePrefixString = is_string($cachePrefix) ? $cachePrefix : '';

        if ($cachePrefixString !== '' && ! str_starts_with($lockPrefix, $cachePrefixString)) {
            return $cachePrefixString.$lockPrefix;
        }

        return $lockPrefix;
    }

    private function cacheConnection(): Connection
    {
        $name = $this->config->get('cache.stores.database.connection');

        return $this->database->connection(is_string($name) && $name !== '' ? $name : null);
    }

    private function lockConnection(): Connection
    {
        $name = $this->config->get('cache.stores.database.lock_connection')
            ?? $this->config->get('cache.stores.database.connection');

        return $this->database->connection(is_string($name) && $name !== '' ? $name : null);
    }

    private function cacheTable(): string
    {
        $table = $this->config->get('cache.stores.database.table', 'cache');

        return is_string($table) && $table !== '' ? $table : 'cache';
    }

    private function lockTable(): string
    {
        $table = $this->config->get('cache.stores.database.lock_table', 'cache_locks');

        return is_string($table) && $table !== '' ? $table : 'cache_locks';
    }

    private function outboxConnection(): Connection
    {
        $name = $this->config->get('spoolrail.outbox.database_connection');

        return $this->database->connection(is_string($name) && $name !== '' ? $name : null);
    }

    private function queueConnection(): RedisConnection
    {
        $connectionName = $this->config->get('queue.connections.redis.connection', 'default');

        return $this->redis->connection(is_string($connectionName) ? $connectionName : 'default');
    }
}
