<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Environment\ContainerTelemetry;
use Aws\Exception\AwsException;
use Aws\Sns\SnsClient;
use Aws\Sqs\SqsClient;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;
use Spoolrail\Spoolrail\Message;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\SnsSqs\ConnectionConfig;
use Spoolrail\Spoolrail\SnsSqs\QueuePolicy;
use Spoolrail\Spoolrail\SnsSqs\ResourceName;
use Spoolrail\Spoolrail\SpoolrailManager;
use Throwable;

class SnsSqsEmulatorAdapter implements DriverAdapter
{
    private const int SQS_BATCH_SIZE = 10;

    private const string DEFAULT_MESSAGE_GROUP = 'spoolrail';

    /** @var list<string> */
    private const array COMPOSE_SERVICES = ['aws'];

    /** @var array<string, string> */
    private const array FIFO_TOPIC_ATTRIBUTES = [
        'FifoTopic' => 'true',
        'FifoThroughputScope' => 'MessageGroup',
    ];

    /** @var array<string, string> */
    private const array FIFO_QUEUE_ATTRIBUTES = [
        'FifoQueue' => 'true',
        'DeduplicationScope' => 'messageGroup',
        'FifoThroughputLimit' => 'perMessageGroupId',
    ];

    public function __construct(
        private readonly Factory $http,
        private readonly Repository $config,
        private readonly MessageEnvelope $envelope,
        private readonly SpoolrailManager $spoolrail,
        private readonly ContainerTelemetry $containerTelemetry,
    ) {}

    public function driver(): Driver
    {
        return Driver::SnsSqs;
    }

    public function verifyAvailable(): void
    {
        $endpoint = $this->endpoint();

        try {
            $response = $this->http->timeout(5)->get("$endpoint/_ministack/health");
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "AWS SNS/SQS emulator (MiniStack) is unreachable at [$endpoint].",
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "AWS SNS/SQS emulator (MiniStack) health check failed at [$endpoint/_ministack/health] with HTTP {$response->status()}.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function prepareIsolatedEnvironment(string $runId, array $options = []): array
    {
        $accountId = self::resolveAccountId($options['account_id'] ?? null);
        $fifo = array_key_exists('fifo', $options)
            ? (bool) $options['fifo']
            : (bool) $this->config->get('spoolrail.connections.snssqs.fifo', true);
        $receiveBatchSize = $this->positiveIntOption(
            $options,
            'receive_batch_size',
            $this->config->integer('spoolrail.connections.snssqs.receive_batch_size', 10),
        );
        $subscriptions = $this->positiveIntOption($options, 'subscriptions', 1);
        $activeSubscriptions = $this->nonNegativeIntOption($options, 'active_subscriptions', $subscriptions);
        $captureHandoffs = ($options['capture_handoffs'] ?? false) === true;
        $processes = $this->positiveIntOption($options, 'processes', 1);
        $handoffDelayUs = $this->nonNegativeIntOption($options, 'handoff_delay_us', 0);
        $ensureTopology = ($options['ensure_topology'] ?? true) === true;

        $region = $this->config->string('spoolrail.connections.snssqs.region', 'us-east-1');
        $endpoint = $this->endpoint();
        $secret = $this->config->string('spoolrail.connections.snssqs.secret', 'test');

        $connectionArray = $this->buildConnectionConfigArray($accountId, $region, $endpoint, $secret, $fifo);
        $this->activateConnectionConfig($connectionArray);

        $topicArns = [];
        $queueUrls = [];
        $subscriptionArns = [];
        $subscriptionsByTopic = [];

        if ($ensureTopology) {
            $connectionConfig = new ConnectionConfig('snssqs', $connectionArray);
            $clientOptions = $connectionConfig->singleAttemptClientOptions();
            $sns = new SnsClient($clientOptions);
            $sqs = new SqsClient($clientOptions);
            $ownershipPrefix = $this->config->string('spoolrail.prefix', 'benchmarks');
            $policyBuilder = new QueuePolicy;

            $plan = self::subscriptionTopicPlan($subscriptions, $activeSubscriptions, $captureHandoffs);

            foreach (array_unique(array_values($plan)) as $logicalTopic) {
                $topicName = ResourceName::topic($logicalTopic, $fifo);
                $result = $sns->createTopic([
                    'Name' => $topicName,
                    'Attributes' => $fifo ? self::FIFO_TOPIC_ATTRIBUTES : [],
                ]);
                $topicArn = $result->get('TopicArn');

                if (! is_string($topicArn) || $topicArn === '') {
                    throw new RuntimeException("MiniStack returned no TopicArn for [$topicName].");
                }

                $topicArns[$logicalTopic] = $topicArn;
                $subscriptionsByTopic[$logicalTopic] = [];
            }

            foreach ($plan as $subscriptionName => $logicalTopic) {
                $topicArn = $topicArns[$logicalTopic];
                $physicalQueue = ResourceName::queue($ownershipPrefix, $subscriptionName, $fifo);
                $queueArn = ResourceName::queueArn($connectionConfig, $physicalQueue);

                $queueAttributes = [
                    ...($fifo ? self::FIFO_QUEUE_ATTRIBUTES : []),
                    'VisibilityTimeout' => (string) $connectionConfig->visibilityTimeout(),
                    'Policy' => $policyBuilder->withRoute($physicalQueue, null, $queueArn, $topicArn),
                ];

                $queueUrl = $sqs->createQueue([
                    'QueueName' => $physicalQueue,
                    'Attributes' => $queueAttributes,
                ])->get('QueueUrl');

                if (! is_string($queueUrl) || $queueUrl === '') {
                    throw new RuntimeException("MiniStack returned no QueueUrl for [$physicalQueue].");
                }

                $subscriptionArn = $sns->subscribe([
                    'TopicArn' => $topicArn,
                    'Protocol' => 'sqs',
                    'Endpoint' => $queueArn,
                    'Attributes' => ['RawMessageDelivery' => 'true'],
                    'ReturnSubscriptionArn' => true,
                ])->get('SubscriptionArn');

                $queueUrls[$subscriptionName] = $queueUrl;
                $subscriptionsByTopic[$logicalTopic][] = $subscriptionName;

                if (is_string($subscriptionArn) && str_starts_with($subscriptionArn, 'arn:')) {
                    $subscriptionArns[] = $subscriptionArn;
                }
            }
        }

        $env = self::buildEnvironmentOverrides(
            accountId: $accountId,
            region: $region,
            endpoint: $endpoint,
            secret: $secret,
            fifo: $fifo,
            receiveBatchSize: $receiveBatchSize,
            subscriptions: $subscriptions,
            activeSubscriptions: $activeSubscriptions,
            captureHandoffs: $captureHandoffs,
            processes: $processes,
            handoffDelayUs: $handoffDelayUs,
        );

        return [
            'run_id' => $runId,
            'driver' => Driver::SnsSqs->value,
            'account_id' => $accountId,
            'region' => $region,
            'endpoint' => $endpoint,
            'secret' => $secret,
            'fifo' => $fifo,
            'topic_arns' => $topicArns,
            'queue_urls' => $queueUrls,
            'subscription_arns' => $subscriptionArns,
            'subscriptions_by_topic' => $subscriptionsByTopic,
            'env' => $env,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function cleanupEnvironment(array $context): void
    {
        $this->spoolrail->forgetConnection('snssqs');

        $accountId = $context['account_id'] ?? null;

        if (! is_string($accountId) || preg_match('/\A\d{12}\z/', $accountId) !== 1) {
            return;
        }

        $clientOptions = $this->clientOptionsFromContext($context);
        $sns = new SnsClient($clientOptions);
        $sqs = new SqsClient($clientOptions);

        $subscriptionArns = is_array($context['subscription_arns'] ?? null)
            ? $context['subscription_arns']
            : [];

        foreach ($subscriptionArns as $arn) {
            if (is_string($arn) && str_starts_with($arn, 'arn:')) {
                $this->ignoreNotFound(static fn (): mixed => $sns->unsubscribe(['SubscriptionArn' => $arn]));
            }
        }

        $queueUrls = is_array($context['queue_urls'] ?? null) ? $context['queue_urls'] : [];

        foreach ($queueUrls as $queueUrl) {
            if (is_string($queueUrl) && $queueUrl !== '') {
                $this->ignoreNotFound(static fn (): mixed => $sqs->deleteQueue(['QueueUrl' => $queueUrl]));
            }
        }

        $topicArns = is_array($context['topic_arns'] ?? null) ? $context['topic_arns'] : [];

        foreach ($topicArns as $topicArn) {
            if (is_string($topicArn) && $topicArn !== '') {
                $this->ignoreNotFound(static fn (): mixed => $sns->deleteTopic(['TopicArn' => $topicArn]));
            }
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

        $targetQueueUrls = $this->targetQueueUrlsForTopic($context, $topic);

        if ($targetQueueUrls === []) {
            throw new RuntimeException("No SQS queues are provisioned for topic [$topic] in benchmark context.");
        }

        $fifo = ($context['fifo'] ?? true) === true;
        $sqs = new SqsClient($this->clientOptionsFromContext($context));
        $payload = Workload::payload($payloadBytes);

        foreach ($targetQueueUrls as $queueUrl) {
            $remaining = $count;

            while ($remaining > 0) {
                $chunkSize = min(self::SQS_BATCH_SIZE, $remaining);
                $messages = [];

                for ($index = 0; $index < $chunkSize; $index++) {
                    $messages[] = Message::make(Workload::EVENT_TYPE, $payload)
                        ->withPublishedAt(CarbonImmutable::now('UTC'));
                }

                $result = $sqs->sendMessageBatch([
                    'QueueUrl' => $queueUrl,
                    'Entries' => self::buildSqsBatchEntries($messages, $fifo, $this->envelope),
                ]);

                $failed = $result->get('Failed');

                if (is_array($failed) && $failed !== []) {
                    throw new RuntimeException('SQS sendMessageBatch failed while seeding backlog.');
                }

                $remaining -= $chunkSize;
            }
        }

        return $count;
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

        $this->activateContextConnection($context);
        $connection = $this->spoolrail->connection('snssqs');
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
     * @param  array<string, mixed>  $context
     */
    public function inspectQueueState(array $context, string $subscription): QueueState
    {
        $queueUrl = $this->resolveQueueUrl($context, $subscription);
        $sqs = new SqsClient($this->clientOptionsFromContext($context));

        $attributes = $sqs->getQueueAttributes([
            'QueueUrl' => $queueUrl,
            'AttributeNames' => [
                'ApproximateNumberOfMessages',
                'ApproximateNumberOfMessagesNotVisible',
            ],
        ])->get('Attributes');

        $attributeMap = is_array($attributes) ? $attributes : [];
        $ready = is_numeric($attributeMap['ApproximateNumberOfMessages'] ?? null)
            ? (int) $attributeMap['ApproximateNumberOfMessages']
            : 0;
        $notVisible = is_numeric($attributeMap['ApproximateNumberOfMessagesNotVisible'] ?? null)
            ? (int) $attributeMap['ApproximateNumberOfMessagesNotVisible']
            : 0;

        return new QueueState(
            ready: $ready,
            unacknowledged: $notVisible,
            containerCpuSeconds: $this->containerCpuSeconds(),
        );
    }

    /**
     * @return list<string>
     */
    public function containerNames(): array
    {
        return ContainerTelemetry::resolveContainers(self::COMPOSE_SERVICES);
    }

    /**
     * Build SQS `sendMessageBatch` entries matching Spoolrail's raw-delivery MessageEnvelope contract.
     *
     * @param  list<Message>  $messages
     * @return list<array{
     *     Id: string,
     *     MessageBody: string,
     *     MessageGroupId?: string,
     *     MessageDeduplicationId?: string
     * }>
     */
    public static function buildSqsBatchEntries(
        array $messages,
        bool $fifo,
        MessageEnvelope $envelope,
    ): array {
        $entries = [];

        foreach ($messages as $index => $message) {
            $entry = [
                'Id' => (string) $index,
                'MessageBody' => $envelope->encode($message),
            ];

            if ($fifo) {
                $entry['MessageGroupId'] = self::DEFAULT_MESSAGE_GROUP;
                $entry['MessageDeduplicationId'] = $message->id;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Build subprocess environment overrides for an isolated MiniStack account.
     *
     * @return array<string, string>
     */
    public static function buildEnvironmentOverrides(
        string $accountId,
        string $region,
        string $endpoint,
        string $secret,
        bool $fifo,
        int $receiveBatchSize = 10,
        int $subscriptions = 1,
        int $activeSubscriptions = 1,
        bool $captureHandoffs = false,
        int $processes = 1,
        int $handoffDelayUs = 0,
    ): array {
        return [
            'SPOOLRAIL_CONNECTION' => Driver::SnsSqs->value,
            'AWS_ACCESS_KEY_ID' => $accountId,
            'AWS_SECRET_ACCESS_KEY' => $secret,
            'AWS_DEFAULT_REGION' => $region,
            'AWS_ACCOUNT_ID' => $accountId,
            'SPOOLRAIL_SNSSQS_ACCOUNT_ID' => $accountId,
            'SPOOLRAIL_AWS_ENDPOINT' => $endpoint,
            'SPOOLRAIL_AWS_FIFO' => $fifo ? 'true' : 'false',
            'SPOOLRAIL_AWS_RECEIVE_BATCH_SIZE' => (string) $receiveBatchSize,
            'SPOOLRAIL_CONSUMER_PROCESSES' => (string) $processes,
            'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => (string) $subscriptions,
            'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => (string) $activeSubscriptions,
            'BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'BENCHMARK_HANDOFF_DELAY_US' => (string) $handoffDelayUs,
            'SPOOLRAIL_BENCHMARK_HANDOFF_DELAY_MICROSECONDS' => (string) $handoffDelayUs,
        ];
    }

    public static function resolveAccountId(mixed $provided): string
    {
        if (is_string($provided) && preg_match('/\A\d{12}\z/', $provided) === 1) {
            return $provided;
        }

        if ($provided !== null) {
            throw new InvalidArgumentException('AWS account_id must be a 12-digit numeric string.');
        }

        return (string) random_int(100_000_000_000, 999_999_999_999);
    }

    /**
     * Map each benchmark subscription name to its logical topic, mirroring routes/subscriptions.php.
     *
     * @return array<string, string>
     */
    public static function subscriptionTopicPlan(
        int $subscriptions,
        int $activeSubscriptions,
        bool $captureHandoffs,
    ): array {
        $plan = [];

        for ($index = 1; $index <= $subscriptions; $index++) {
            $active = intdiv($index * $activeSubscriptions, $subscriptions)
                > intdiv(($index - 1) * $activeSubscriptions, $subscriptions);

            $plan[Workload::subscription($index)] = $captureHandoffs && ! $active
                ? Workload::IDLE_TOPIC
                : Workload::TOPIC;
        }

        return $plan;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildConnectionConfigArray(
        string $accountId,
        string $region,
        string $endpoint,
        string $secret,
        bool $fifo,
    ): array {
        $base = $this->config->get('spoolrail.connections.snssqs', []);
        $config = [];

        if (is_array($base)) {
            foreach ($base as $key => $value) {
                if (is_string($key)) {
                    $config[$key] = $value;
                }
            }
        }

        return [
            ...$config,
            'driver' => 'snssqs',
            'key' => $accountId,
            'secret' => $secret,
            'token' => null,
            'region' => $region,
            'account_id' => $accountId,
            'endpoint' => $endpoint,
            'fifo' => $fifo,
        ];
    }

    /**
     * @param  array<string, mixed>  $connectionArray
     */
    private function activateConnectionConfig(array $connectionArray): void
    {
        $this->config->set('spoolrail.connections.snssqs', $connectionArray);
        $this->spoolrail->forgetConnection('snssqs');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function activateContextConnection(array $context): void
    {
        $accountId = $this->contextString($context, 'account_id');
        $region = is_string($context['region'] ?? null) ? $context['region'] : 'us-east-1';
        $endpoint = is_string($context['endpoint'] ?? null) ? $context['endpoint'] : $this->endpoint();
        $secret = is_string($context['secret'] ?? null) ? $context['secret'] : 'test';
        $fifo = ($context['fifo'] ?? true) === true;

        $currentAccount = $this->config->get('spoolrail.connections.snssqs.account_id');
        $currentFifo = $this->config->get('spoolrail.connections.snssqs.fifo');

        if ($currentAccount !== $accountId || $currentFifo !== $fifo) {
            $this->activateConnectionConfig(
                $this->buildConnectionConfigArray($accountId, $region, $endpoint, $secret, $fifo),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function clientOptionsFromContext(array $context): array
    {
        $accountId = $this->contextString($context, 'account_id');
        $region = is_string($context['region'] ?? null) ? $context['region'] : 'us-east-1';
        $endpoint = is_string($context['endpoint'] ?? null) ? $context['endpoint'] : $this->endpoint();
        $secret = is_string($context['secret'] ?? null) ? $context['secret'] : 'test';
        $fifo = ($context['fifo'] ?? true) === true;

        $connectionConfig = new ConnectionConfig(
            'snssqs',
            $this->buildConnectionConfigArray($accountId, $region, $endpoint, $secret, $fifo),
        );

        return $connectionConfig->singleAttemptClientOptions();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    private function targetQueueUrlsForTopic(array $context, string $topic): array
    {
        $queueUrls = is_array($context['queue_urls'] ?? null) ? $context['queue_urls'] : [];
        $byTopic = is_array($context['subscriptions_by_topic'] ?? null) ? $context['subscriptions_by_topic'] : [];

        if (isset($byTopic[$topic]) && is_array($byTopic[$topic])) {
            $urls = [];

            foreach ($byTopic[$topic] as $subscription) {
                if (is_string($subscription) && is_string($queueUrls[$subscription] ?? null)) {
                    $urls[] = $queueUrls[$subscription];
                }
            }

            return $urls;
        }

        $urls = [];

        foreach ($queueUrls as $url) {
            if (is_string($url)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveQueueUrl(array $context, string $subscription): string
    {
        $queueUrls = is_array($context['queue_urls'] ?? null) ? $context['queue_urls'] : [];

        if (is_string($queueUrls[$subscription] ?? null) && $queueUrls[$subscription] !== '') {
            return $queueUrls[$subscription];
        }

        $fifo = ($context['fifo'] ?? true) === true;
        $accountId = $this->contextString($context, 'account_id');
        $ownershipPrefix = $this->config->string('spoolrail.prefix', 'benchmarks');
        $sqs = new SqsClient($this->clientOptionsFromContext($context));

        $queueUrl = $sqs->getQueueUrl([
            'QueueName' => ResourceName::queue($ownershipPrefix, $subscription, $fifo),
            'QueueOwnerAWSAccountId' => $accountId,
        ])->get('QueueUrl');

        if (! is_string($queueUrl) || $queueUrl === '') {
            throw new RuntimeException("Could not resolve SQS QueueUrl for subscription [$subscription].");
        }

        return $queueUrl;
    }

    private function endpoint(): string
    {
        return rtrim($this->config->string('spoolrail.connections.snssqs.endpoint', 'http://127.0.0.1:4567'), '/');
    }

    private function containerCpuSeconds(): ?float
    {
        foreach ($this->containerNames() as $containerName) {
            $cpu = $this->containerTelemetry->containerCpuSeconds($containerName);

            if ($cpu !== null) {
                return $cpu;
            }
        }

        return null;
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function ignoreNotFound(callable $callback): void
    {
        try {
            $callback();
        } catch (AwsException $exception) {
            $code = (string) $exception->getAwsErrorCode();

            if ($exception->getStatusCode() === 404
                || str_contains($code, 'NotFound')
                || str_contains($code, 'NonExistent')) {
                return;
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function contextString(array $context, string $key): string
    {
        $value = $context[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("AWS benchmark context is missing [$key].");
        }

        return $value;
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
}
