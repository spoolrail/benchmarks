<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use App\Benchmarks\Core\Driver;
use App\Benchmarks\Core\QueueState;
use App\Benchmarks\Core\Workload;
use App\Benchmarks\Environment\ContainerTelemetry;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use RuntimeException;
use Spoolrail\Spoolrail\Message;
use Spoolrail\Spoolrail\MessageEnvelope;
use Spoolrail\Spoolrail\PubSub\ResourceName;
use Spoolrail\Spoolrail\SpoolrailManager;
use Throwable;

class PubSubEmulatorAdapter implements DriverAdapter
{
    private const int REST_PUBLISH_BATCH_SIZE = 500;

    private const string DEFAULT_EMULATOR_HOST = '127.0.0.1:8086';

    private const string DEFAULT_ORDERING_KEY = 'spoolrail';

    /** @var list<string> */
    private const array COMPOSE_SERVICES = ['pubsub'];

    public function __construct(
        private readonly Factory $http,
        private readonly Repository $config,
        private readonly MessageEnvelope $envelope,
        private readonly SpoolrailManager $spoolrail,
        private readonly ContainerTelemetry $containerTelemetry,
    ) {}

    public function driver(): Driver
    {
        return Driver::PubSub;
    }

    public function verifyAvailable(): void
    {
        $host = $this->emulatorHost();
        $url = "http://$host/v1/projects/spoolrail/topics";

        try {
            $response = $this->http->timeout(5)->get($url);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                "Google Pub/Sub emulator is unreachable at [$host].",
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                "Google Pub/Sub emulator health check failed at [$url] with HTTP {$response->status()}.",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function prepareIsolatedEnvironment(string $runId, array $options = []): array
    {
        $projectId = self::projectId($runId);
        $emulatorHost = $this->emulatorHost();
        $messageOrdering = array_key_exists('message_ordering', $options)
            ? (bool) $options['message_ordering']
            : (bool) $this->config->get('spoolrail.connections.pubsub.message_ordering', true);
        $exactlyOnce = array_key_exists('exactly_once', $options)
            ? (bool) $options['exactly_once']
            : (bool) $this->config->get('spoolrail.connections.pubsub.exactly_once', false);
        $receiveBatchSize = $this->positiveIntOption(
            $options,
            'receive_batch_size',
            $this->config->integer('spoolrail.connections.pubsub.receive_batch_size', 25),
        );
        $subscriptions = $this->positiveIntOption($options, 'subscriptions', 1);
        $activeSubscriptions = $this->nonNegativeIntOption($options, 'active_subscriptions', $subscriptions);
        $captureHandoffs = ($options['capture_handoffs'] ?? false) === true;
        $processes = $this->positiveIntOption($options, 'processes', 1);
        $handoffDelayUs = $this->nonNegativeIntOption($options, 'handoff_delay_us', 0);
        $ensureTopology = ($options['ensure_topology'] ?? true) === true;

        $this->activateEmulatorConfig($projectId, $emulatorHost, $messageOrdering, $exactlyOnce);

        $topics = [];
        $physicalSubscriptions = [];

        if ($ensureTopology) {
            $ownershipPrefix = $this->config->string('spoolrail.prefix', 'benchmarks');
            $ackDeadline = $this->config->integer('spoolrail.connections.pubsub.acknowledgment_deadline', 30);
            $plan = SnsSqsEmulatorAdapter::subscriptionTopicPlan($subscriptions, $activeSubscriptions, $captureHandoffs);

            foreach (array_unique(array_values($plan)) as $logicalTopic) {
                $topicName = ResourceName::topic($logicalTopic);
                $this->createTopic($emulatorHost, $projectId, $topicName);
                $topics[] = $topicName;
            }

            foreach ($plan as $subscriptionName => $logicalTopic) {
                $physicalSubscription = ResourceName::subscription($ownershipPrefix, $subscriptionName);
                $this->createSubscription(
                    $emulatorHost,
                    $projectId,
                    $physicalSubscription,
                    ResourceName::topic($logicalTopic),
                    $ackDeadline,
                    $messageOrdering,
                    $exactlyOnce,
                );
                $physicalSubscriptions[] = $physicalSubscription;
            }
        }

        $env = self::buildEnvironmentOverrides(
            projectId: $projectId,
            emulatorHost: $emulatorHost,
            messageOrdering: $messageOrdering,
            exactlyOnce: $exactlyOnce,
            receiveBatchSize: $receiveBatchSize,
            subscriptions: $subscriptions,
            activeSubscriptions: $activeSubscriptions,
            captureHandoffs: $captureHandoffs,
            processes: $processes,
            handoffDelayUs: $handoffDelayUs,
        );

        return [
            'run_id' => $runId,
            'driver' => Driver::PubSub->value,
            'project_id' => $projectId,
            'emulator_host' => $emulatorHost,
            'message_ordering' => $messageOrdering,
            'exactly_once' => $exactlyOnce,
            'topics' => $topics,
            'subscriptions' => $physicalSubscriptions,
            'env' => $env,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function cleanupEnvironment(array $context): void
    {
        $this->spoolrail->forgetConnection('pubsub');

        $projectId = $context['project_id'] ?? null;
        $emulatorHost = is_string($context['emulator_host'] ?? null) && $context['emulator_host'] !== ''
            ? $context['emulator_host']
            : $this->emulatorHost();

        if (! is_string($projectId) || $projectId === '') {
            return;
        }

        $subscriptions = is_array($context['subscriptions'] ?? null) ? $context['subscriptions'] : [];

        foreach ($subscriptions as $subscription) {
            if (is_string($subscription) && $subscription !== '') {
                $response = $this->http->delete(
                    "http://$emulatorHost/v1/projects/".rawurlencode($projectId).'/subscriptions/'.rawurlencode($subscription),
                );

                if ($response->status() !== 404) {
                    $response->throw();
                }
            }
        }

        $topics = is_array($context['topics'] ?? null) ? $context['topics'] : [];

        foreach ($topics as $topic) {
            if (is_string($topic) && $topic !== '') {
                $response = $this->http->delete(
                    "http://$emulatorHost/v1/projects/".rawurlencode($projectId).'/topics/'.rawurlencode($topic),
                );

                if ($response->status() !== 404) {
                    $response->throw();
                }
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

        $projectId = $this->contextString($context, 'project_id');
        $emulatorHost = is_string($context['emulator_host'] ?? null) && $context['emulator_host'] !== ''
            ? $context['emulator_host']
            : $this->emulatorHost();
        $messageOrdering = ($context['message_ordering'] ?? true) === true;

        $endpoint = "http://$emulatorHost/v1/projects/".rawurlencode($projectId).'/topics/'.rawurlencode(ResourceName::topic($topic)).':publish';
        $payload = Workload::payload($payloadBytes);
        $published = 0;

        while ($published < $count) {
            $chunkSize = min(self::REST_PUBLISH_BATCH_SIZE, $count - $published);
            $messages = [];

            for ($index = 0; $index < $chunkSize; $index++) {
                $messages[] = Message::make(Workload::EVENT_TYPE, $payload)
                    ->withPublishedAt(CarbonImmutable::now('UTC'));
            }

            $response = $this->http->timeout(30)->post($endpoint, [
                'messages' => self::buildRestPublishMessages($messages, $messageOrdering, $this->envelope),
            ])->throw();

            $body = $response->json();
            $messageIds = is_array($body) ? ($body['messageIds'] ?? null) : null;

            if (! is_array($messageIds) || count($messageIds) !== $chunkSize) {
                throw new RuntimeException(
                    "Google Pub/Sub emulator returned unexpected messageIds count while seeding [$topic].",
                );
            }

            $published += $chunkSize;
        }

        return $published;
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

        $projectId = $this->contextString($context, 'project_id');
        $emulatorHost = is_string($context['emulator_host'] ?? null) && $context['emulator_host'] !== ''
            ? $context['emulator_host']
            : $this->emulatorHost();
        $messageOrdering = ($context['message_ordering'] ?? true) === true;
        $exactlyOnce = ($context['exactly_once'] ?? false) === true;

        $this->activateEmulatorConfig($projectId, $emulatorHost, $messageOrdering, $exactlyOnce);
        $connection = $this->spoolrail->connection('pubsub');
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
     * The Google Pub/Sub emulator exposes no REST endpoint for ready/unacknowledged
     * backlog depth; returns zero queue counts alongside emulator container CPU seconds.
     *
     * @param  array<string, mixed>  $context
     */
    public function inspectQueueState(array $context, string $subscription): QueueState
    {
        return new QueueState(
            ready: 0,
            unacknowledged: 0,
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
     * Build REST `:publish` message payloads matching Spoolrail's PubSubDriver format.
     *
     * @param  list<Message>  $messages
     * @return list<array{data: string, orderingKey?: string}>
     */
    public static function buildRestPublishMessages(
        array $messages,
        bool $messageOrdering,
        MessageEnvelope $envelope,
    ): array {
        $batch = [];

        foreach ($messages as $message) {
            $entry = [
                'data' => base64_encode($envelope->encode($message)),
            ];

            if ($messageOrdering) {
                $entry['orderingKey'] = self::DEFAULT_ORDERING_KEY;
            }

            $batch[] = $entry;
        }

        return $batch;
    }

    /**
     * Build subprocess environment overrides ensuring endpoint/credentials stay unset
     * so Spoolrail's PubSub ConnectionConfig accepts PUBSUB_EMULATOR_HOST.
     *
     * @return array<string, string>
     */
    public static function buildEnvironmentOverrides(
        string $projectId,
        string $emulatorHost,
        bool $messageOrdering = true,
        bool $exactlyOnce = false,
        int $receiveBatchSize = 25,
        int $subscriptions = 1,
        int $activeSubscriptions = 1,
        bool $captureHandoffs = false,
        int $processes = 1,
        int $handoffDelayUs = 0,
    ): array {
        return [
            'SPOOLRAIL_CONNECTION' => Driver::PubSub->value,
            'GOOGLE_CLOUD_PROJECT' => $projectId,
            'PUBSUB_EMULATOR_HOST' => $emulatorHost,
            'SPOOLRAIL_GOOGLE_CREDENTIALS' => '',
            'SPOOLRAIL_GOOGLE_PUBSUB_ENDPOINT' => '',
            'SPOOLRAIL_PUBSUB_MESSAGE_ORDERING' => $messageOrdering ? 'true' : 'false',
            'SPOOLRAIL_PUBSUB_EXACTLY_ONCE' => $exactlyOnce ? 'true' : 'false',
            'SPOOLRAIL_PUBSUB_RECEIVE_BATCH_SIZE' => (string) $receiveBatchSize,
            'SPOOLRAIL_CONSUMER_PROCESSES' => (string) $processes,
            'SPOOLRAIL_BENCHMARK_SUBSCRIPTIONS' => (string) $subscriptions,
            'SPOOLRAIL_BENCHMARK_ACTIVE_SUBSCRIPTIONS' => (string) $activeSubscriptions,
            'BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'SPOOLRAIL_BENCHMARK_CAPTURE_HANDOFFS' => $captureHandoffs ? 'true' : 'false',
            'BENCHMARK_HANDOFF_DELAY_US' => (string) $handoffDelayUs,
            'SPOOLRAIL_BENCHMARK_HANDOFF_DELAY_MICROSECONDS' => (string) $handoffDelayUs,
        ];
    }

    public static function projectId(string $runId): string
    {
        $sanitized = strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', $runId) ?? $runId);
        $sanitized = trim(preg_replace('/-+/', '-', $sanitized) ?? $sanitized, '-');

        if ($sanitized === '') {
            $sanitized = bin2hex(random_bytes(4));
        }

        $candidate = substr("bench-$sanitized", 0, 30);
        $candidate = rtrim($candidate, '-');

        if (strlen($candidate) < 6) {
            $candidate .= '000000';
            $candidate = substr($candidate, 0, 6);
        }

        return $candidate;
    }

    private function activateEmulatorConfig(
        string $projectId,
        string $emulatorHost,
        bool $messageOrdering,
        bool $exactlyOnce,
    ): void {
        putenv("PUBSUB_EMULATOR_HOST=$emulatorHost");

        $base = $this->config->get('spoolrail.connections.pubsub', []);
        $config = is_array($base) ? $base : [];

        $updated = [
            ...$config,
            'driver' => 'pubsub',
            'project_id' => $projectId,
            'credentials' => null,
            'endpoint' => null,
            'message_ordering' => $messageOrdering,
            'exactly_once' => $exactlyOnce,
        ];

        $this->config->set('spoolrail.connections.pubsub', $updated);
        $this->spoolrail->forgetConnection('pubsub');
    }

    private function createTopic(string $emulatorHost, string $projectId, string $topicName): void
    {
        $response = $this->http
            ->withBody('{}', 'application/json')
            ->put(
                "http://$emulatorHost/v1/projects/".rawurlencode($projectId).'/topics/'.rawurlencode($topicName),
            );

        if ($response->status() !== 409) {
            $response->throw();
        }
    }

    private function createSubscription(
        string $emulatorHost,
        string $projectId,
        string $physicalSubscription,
        string $topicName,
        int $ackDeadlineSeconds,
        bool $messageOrdering,
        bool $exactlyOnce,
    ): void {
        $response = $this->http->put(
            "http://$emulatorHost/v1/projects/".rawurlencode($projectId).'/subscriptions/'.rawurlencode($physicalSubscription),
            [
                'topic' => ResourceName::topicPath($projectId, $topicName),
                'ackDeadlineSeconds' => $ackDeadlineSeconds,
                'enableMessageOrdering' => $messageOrdering,
                'enableExactlyOnceDelivery' => $exactlyOnce,
            ],
        );

        if ($response->status() !== 409) {
            $response->throw();
        }
    }

    private function emulatorHost(): string
    {
        $host = getenv('PUBSUB_EMULATOR_HOST');

        if (is_string($host) && trim($host) !== '') {
            return trim($host);
        }

        return self::DEFAULT_EMULATOR_HOST;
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
     * @param  array<string, mixed>  $context
     */
    private function contextString(array $context, string $key): string
    {
        $value = $context[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Google Pub/Sub benchmark context is missing [$key].");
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
