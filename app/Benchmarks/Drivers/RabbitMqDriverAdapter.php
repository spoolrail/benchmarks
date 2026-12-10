<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Environment\ContainerTelemetry;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use InvalidArgumentException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AbstractConnection;
use PhpAmqpLib\Message\AMQPMessage;
use RuntimeException;
use Spoolrail\Spoolrail\Message;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\RabbitMq\ConnectionConfig;
use Spoolrail\Spoolrail\RabbitMq\Connector;
use Spoolrail\Spoolrail\RabbitMq\ResourceName;
use Spoolrail\Spoolrail\SpoolrailManager;
use Symfony\Component\Process\Process;

class RabbitMqDriverAdapter implements DriverAdapter
{
    private const int SEED_BATCH_SIZE = 1_000;

    private const string ENTRY_NODE = 'rabbit@rabbitmq1';

    /** @var list<string> */
    private const array CLUSTER_NODES = [
        'rabbit@rabbitmq1',
        'rabbit@rabbitmq2',
        'rabbit@rabbitmq3',
    ];

    /** @var list<string> */
    private const array COMPOSE_SERVICES = [
        'rabbitmq1',
        'rabbitmq2',
        'rabbitmq3',
    ];

    public function __construct(
        private readonly Application $app,
        private readonly Factory $http,
        private readonly Repository $config,
        private readonly Connector $connector,
        private readonly MessageEnvelope $envelope,
        private readonly SpoolrailManager $spoolrail,
        private readonly ContainerTelemetry $containerTelemetry,
        private readonly int $availabilityTimeoutSeconds = 30,
    ) {}

    public function driver(): Driver
    {
        return Driver::RabbitMq;
    }

    public function verifyAvailable(): void
    {
        $this->waitUntil(
            $this->clusterIsReady(...),
            $this->availabilityTimeoutSeconds,
            'the 3-node RabbitMQ cluster',
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function prepareIsolatedEnvironment(string $runId, array $options = []): array
    {
        $queueType = $this->resolveQueueType($options['queue_type'] ?? 'classic');
        $subscriptions = $this->positiveIntOption($options, 'subscriptions', 1);
        $activeSubscriptions = $this->nonNegativeIntOption($options, 'active_subscriptions', $subscriptions);
        $captureHandoffs = ($options['capture_handoffs'] ?? false) === true;
        $prefetch = $this->positiveIntOption($options, 'prefetch', 10);
        $processes = $this->positiveIntOption($options, 'processes', 1);
        $handoffDelayUs = $this->nonNegativeIntOption($options, 'handoff_delay_us', 0);
        $ensureTopology = ($options['ensure_topology'] ?? true) === true;

        $vhost = self::vhostName($runId, $queueType);
        $this->recreateVhost($vhost, $queueType, $runId);
        $this->activateVhost($vhost);

        $env = [
            'SPOOLRAIL_CONNECTION' => Driver::RabbitMq->value,
            'RABBITMQ_VHOST' => $vhost,
            'SPOOLRAIL_RABBITMQ_PREFETCH' => (string) $prefetch,
            'SPOOLRAIL_CONSUMER_PROCESSES' => (string) $processes,
            'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => (string) $subscriptions,
            'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => (string) $activeSubscriptions,
            'BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'BENCHMARK_HANDOFF_DELAY_US' => (string) $handoffDelayUs,
            'SPOOLRAIL_BENCHMARK_HANDOFF_DELAY_MICROSECONDS' => (string) $handoffDelayUs,
        ];

        if ($ensureTopology) {
            $this->runEnsureTopology($env, $subscriptions);
            $this->verifyQueueTopology($vhost, $queueType, Workload::SUBSCRIPTION);
        }

        return [
            'run_id' => $runId,
            'driver' => Driver::RabbitMq->value,
            'vhost' => $vhost,
            'queue_type' => $queueType,
            'subscriptions' => $subscriptions,
            'env' => $env,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function cleanupEnvironment(array $context): void
    {
        $this->spoolrail->forgetConnection('rabbitmq');

        $vhost = $context['vhost'] ?? null;

        if (! is_string($vhost) || $vhost === '') {
            return;
        }

        $response = $this->managementRequest()->delete('/api/vhosts/'.rawurlencode($vhost));

        if ($response->status() !== 404) {
            $response->throw();
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function seedBacklog(array $context, string $topic, int $count, int $payloadBytes): int
    {
        if ($count <= 0) {
            return 0;
        }

        $vhost = $this->contextVhost($context);
        $connectionOptions = $this->config->get('spoolrail.connections.rabbitmq');

        if (! is_array($connectionOptions)) {
            throw new RuntimeException('The Spoolrail RabbitMQ connection configuration must be an array.');
        }

        $connectionOptions['vhost'] = $vhost;
        $connectionConfig = new ConnectionConfig('rabbitmq', $connectionOptions);
        $connection = $this->connector->connect($connectionConfig);
        $channel = null;

        try {
            $channel = $connection->channel();
            $channel->confirm_select();
            $channel->set_nack_handler(static function (): void {
                throw new RuntimeException('RabbitMQ rejected a backlog seed batch.');
            });

            return $this->publishSeedBatches($channel, $connectionConfig, $topic, $count, $payloadBytes);
        } finally {
            $this->closeChannelAndConnection($channel, $connection);
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{
     *     published: int,
     *     elapsed_seconds: float,
     *     rpc_count: int,
     *     latencies_ms: list<float>
     * }
     */
    public function publishBatchOrSingle(array $context, string $topic, int $count, int $payloadBytes): array
    {
        if ($count <= 0) {
            return [
                'published' => 0,
                'elapsed_seconds' => 0.0,
                'rpc_count' => 0,
                'latencies_ms' => [],
            ];
        }

        $this->activateVhost($this->contextVhost($context));
        $connection = $this->spoolrail->connection('rabbitmq');
        $payload = Workload::payload($payloadBytes);

        $latenciesMs = [];
        $startedAt = hrtime(true);

        for ($index = 0; $index < $count; $index++) {
            $publishStart = hrtime(true);
            $connection->publish($topic, Message::make(Workload::EVENT_TYPE, $payload));
            $latenciesMs[] = (hrtime(true) - $publishStart) / 1_000_000.0;
        }

        $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000.0;

        return [
            'published' => $count,
            'elapsed_seconds' => $elapsedSeconds,
            'rpc_count' => $count,
            'latencies_ms' => $latenciesMs,
        ];
    }

    /**
     * Inspect RabbitMQ queue counts via the Management HTTP API.
     * MUST ONLY be called outside timed measurement windows.
     *
     * @param  array<string, mixed>  $context
     */
    public function inspectQueueState(array $context, string $subscription): QueueState
    {
        $vhost = $this->contextVhost($context);
        $queue = $this->managementRequest()
            ->get($this->queuePath($vhost, $subscription))
            ->throw()
            ->json();

        if (! is_array($queue)) {
            throw new RuntimeException('RabbitMQ returned an invalid queue payload.');
        }

        return new QueueState(
            ready: $this->integerField($queue, 'messages_ready'),
            unacknowledged: $this->integerField($queue, 'messages_unacknowledged'),
            containerCpuSeconds: $this->totalContainerCpuSeconds(),
        );
    }

    /**
     * @return list<string>
     */
    public function containerNames(): array
    {
        return ContainerTelemetry::resolveContainers(self::COMPOSE_SERVICES);
    }

    public static function vhostName(string $runId, string $queueType): string
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '-', $runId) ?? $runId;
        $sanitized = trim($sanitized, '-');

        if ($sanitized === '') {
            $sanitized = bin2hex(random_bytes(4));
        }

        return "bench-$queueType-$sanitized";
    }

    /**
     * Assert that a RabbitMQ queue matches the required queue type and cluster placement.
     *
     * @param  array<array-key, mixed>  $queue
     */
    public static function assertQueuePlacement(string $queueType, array $queue): void
    {
        if (($queue['type'] ?? null) !== $queueType) {
            throw new RuntimeException("The RabbitMQ benchmark queue is not [$queueType].");
        }

        if ($queueType === 'classic') {
            if (($queue['node'] ?? null) !== self::ENTRY_NODE) {
                throw new RuntimeException('The classic queue is not hosted on the benchmark entry node ['.self::ENTRY_NODE.'].');
            }

            return;
        }

        $members = self::nodeNames($queue['members'] ?? null);
        $expected = self::CLUSTER_NODES;
        sort($members);
        sort($expected);

        if (($queue['leader'] ?? null) !== self::ENTRY_NODE || $members !== $expected) {
            throw new RuntimeException('The quorum queue does not have the expected leader ['.self::ENTRY_NODE.'] and 3 cluster members.');
        }
    }

    private function clusterIsReady(): bool
    {
        $response = $this->managementRequest()->get('/api/nodes');

        if (! $response->successful()) {
            return false;
        }

        $nodes = $response->json();

        if (! is_array($nodes)) {
            return false;
        }

        $running = collect($nodes)
            ->whereStrict('running', true)
            ->pluck('name')
            ->filter(static fn (mixed $name): bool => is_string($name))
            ->sort()
            ->values()
            ->all();

        $expected = self::CLUSTER_NODES;
        sort($expected);

        return $running === $expected;
    }

    private function recreateVhost(string $vhost, string $queueType, string $runId): void
    {
        $encodedVhost = rawurlencode($vhost);
        $delete = $this->managementRequest()->delete("/api/vhosts/$encodedVhost");

        if ($delete->status() !== 404) {
            $delete->throw();
        }

        $this->managementRequest()->put("/api/vhosts/$encodedVhost", [
            'description' => "Spoolrail $queueType benchmark ($runId)",
            'tags' => [],
            'default_queue_type' => $queueType,
        ])->throw();

        $username = rawurlencode($this->config->string('spoolrail.connections.rabbitmq.username', 'benchmark'));
        $this->managementRequest()->put(
            "/api/permissions/$encodedVhost/$username",
            ['configure' => '.*', 'write' => '.*', 'read' => '.*'],
        )->throw();
    }

    private function activateVhost(string $vhost): void
    {
        $current = $this->config->get('spoolrail.connections.rabbitmq.vhost');

        if ($current !== $vhost) {
            $this->config->set('spoolrail.connections.rabbitmq.vhost', $vhost);
            $this->spoolrail->forgetConnection('rabbitmq');
        }
    }

    /**
     * @param  array<string, string>  $env
     */
    private function runEnsureTopology(array $env, int $subscriptions): void
    {
        $process = new Process(
            [
                PHP_BINARY,
                $this->app->basePath('artisan'),
                'spoolrail:ensure-topology',
                '--no-interaction',
            ],
            $this->app->basePath(),
            $env,
        );
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(
                "Spoolrail could not create the $subscriptions-subscription RabbitMQ topology. "
                .$process->getErrorOutput()
                .$process->getOutput(),
            );
        }
    }

    private function verifyQueueTopology(string $vhost, string $queueType, string $subscription): void
    {
        $queue = [];
        $this->waitUntil(function () use ($vhost, $subscription, &$queue): bool {
            $response = $this->managementRequest()->get($this->queuePath($vhost, $subscription));

            if ($response->status() === 404) {
                return false;
            }

            $payload = $response->throw()->json();

            if (! is_array($payload)) {
                return false;
            }

            $queue = $payload;

            return true;
        }, 30, "RabbitMQ $queueType queue [$subscription]");

        self::assertQueuePlacement($queueType, $queue);
    }

    private function publishSeedBatches(
        AMQPChannel $channel,
        ConnectionConfig $config,
        string $topic,
        int $count,
        int $payloadBytes,
    ): int {
        $payload = Workload::payload($payloadBytes);
        $batch = 0;
        $published = 0;

        for ($index = 0; $index < $count; $index++) {
            $publishedAt = CarbonImmutable::now('UTC');
            $message = Message::make(Workload::EVENT_TYPE, $payload)->withPublishedAt($publishedAt);

            $channel->batch_basic_publish(
                new AMQPMessage($this->envelope->encode($message), [
                    'content_type' => 'application/json',
                    'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                    'message_id' => $message->id,
                    'type' => $message->type,
                    'timestamp' => $publishedAt->getTimestamp(),
                ]),
                ResourceName::topic($topic),
            );

            $batch++;
            $published++;

            if ($batch === self::SEED_BATCH_SIZE) {
                $this->confirmBatch($channel, $config);
                $batch = 0;
            }
        }

        if ($batch > 0) {
            $this->confirmBatch($channel, $config);
        }

        return $published;
    }

    private function confirmBatch(AMQPChannel $channel, ConnectionConfig $config): void
    {
        $channel->publish_batch();
        $channel->wait_for_pending_acks($config->publisherConfirmTimeout());
    }

    private function closeChannelAndConnection(?AMQPChannel $channel, AbstractConnection $connection): void
    {
        try {
            if ($channel?->is_open() === true) {
                $channel->close();
            }
        } finally {
            if ($connection->isConnected()) {
                $connection->close();
            }
        }
    }

    private function totalContainerCpuSeconds(): ?float
    {
        $total = 0.0;
        $found = false;

        foreach ($this->containerNames() as $containerName) {
            $cpu = $this->containerTelemetry->containerCpuSeconds($containerName);

            if ($cpu !== null) {
                $total += $cpu;
                $found = true;
            }
        }

        return $found ? $total : null;
    }

    private function queuePath(string $vhost, string $subscription): string
    {
        $prefix = $this->config->string('spoolrail.prefix', 'benchmarks');
        $queueName = ResourceName::queue($prefix, $subscription);

        return '/api/queues/'.rawurlencode($vhost).'/'.rawurlencode($queueName);
    }

    private function managementRequest(): PendingRequest
    {
        return $this->http
            ->baseUrl(rtrim($this->config->string('spoolrail.connections.rabbitmq.management.url'), '/'))
            ->withBasicAuth(
                $this->config->string('spoolrail.connections.rabbitmq.management.username'),
                $this->config->string('spoolrail.connections.rabbitmq.management.password'),
            );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function contextVhost(array $context): string
    {
        $vhost = $context['vhost'] ?? null;

        if (! is_string($vhost) || $vhost === '') {
            throw new InvalidArgumentException('RabbitMQ benchmark context is missing [vhost].');
        }

        return $vhost;
    }

    private function resolveQueueType(mixed $queueType): string
    {
        if (! is_string($queueType) || ! in_array($queueType, ['classic', 'quorum'], true)) {
            throw new InvalidArgumentException('RabbitMQ queue_type must be [classic] or [quorum].');
        }

        return $queueType;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function positiveIntOption(array $options, string $key, int $default): int
    {
        $value = $options[$key] ?? $default;

        return is_int($value) && $value >= 1 ? $value : $default;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function nonNegativeIntOption(array $options, string $key, int $default): int
    {
        $value = $options[$key] ?? $default;

        return is_int($value) && $value >= 0 ? $value : $default;
    }

    /**
     * @param  array<array-key, mixed>  $queue
     */
    private function integerField(array $queue, string $field): int
    {
        if (! array_key_exists($field, $queue)) {
            return 0;
        }

        $value = $queue[$field];

        if (! is_int($value)) {
            throw new RuntimeException("RabbitMQ returned an invalid [$field] value.");
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function nodeNames(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException('RabbitMQ returned an invalid node list.');
        }

        $names = [];

        foreach ($value as $name) {
            if (! is_string($name)) {
                throw new RuntimeException('RabbitMQ returned an invalid node list.');
            }

            $names[] = $name;
        }

        return $names;
    }

    /**
     * @param  callable(): bool  $condition
     */
    private function waitUntil(callable $condition, int $timeoutSeconds, string $description): void
    {
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;

        do {
            if ($condition()) {
                return;
            }

            usleep(100_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException("Timed out waiting for $description.");
    }
}
