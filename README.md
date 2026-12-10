# Spoolrail Benchmarks

An independent, headless Laravel CLI harness for measuring [Spoolrail](https://github.com/spoolrail/spoolrail) performance from outside the package. Each run saves a Markdown report in `storage/benchmarks/` without enforcing static thresholds.

## Setup

Requires PHP 8.4+, Composer, Docker, and `ext-redis` (recommended for production-parity Redis runs):

```bash
composer setup
docker compose up -d --wait
```

All services start on dedicated ports with ephemeral storage and auto-migrated MySQL tables (`docker compose down` clears all state).

## Usage

Run benchmarks sequentially with no external Queue worker running. Use `php artisan benchmark --help` and `php artisan benchmark:compare --help` for full options (`composer bench` and `composer bench:compare` are shorthand aliases).

```bash
php artisan benchmark
php artisan benchmark throughput --quick
php artisan benchmark throughput --store=mysql --label=innodb
php artisan benchmark outbox
php artisan benchmark memory --driver=snssqs
php artisan benchmark:compare
```

`benchmark:compare` runs interleaved A/B comparisons between the installed Spoolrail checkout and `main` (pass `--base` or `--candidate` for other refs or paths). Advanced workload defaults (runs, durations, payload sizes, prefetch, subscriptions) live in `config/benchmarks.php`.

## Drivers

The RabbitMQ benchmark is much more complete than the AWS and Google Pub/Sub benchmarks. RabbitMQ runs a real local 3-node broker, so all five suites (`throughput`, `outbox`, `runtime`, `resources`, `memory`) produce full end-to-end results. AWS (MiniStack) and Google Pub/Sub (Cloud SDK emulator) run local in-memory HTTP emulators without real cloud networking or broker infrastructure, so their benchmarks are intentionally narrower and measure only Spoolrail's PHP/SDK client overhead, MySQL outbox staging with PHP/SDK drain overhead, and same-driver commit regressions.

| Driver             | Target                   | Measures                                                                                                                                                                     | Omits                                                                                                                                         |
| ------------------ | ------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| **RabbitMQ**       | Real local 3-node broker | Full end-to-end latency, publish and consume throughput, outbox staging and draining, multi-subscription fairness, graceful shutdown, startup and idle resources, and memory | Real network hops beyond localhost                                                                                                            |
| **AWS (SNS/SQS)**  | Local MiniStack emulator | PHP and AWS SDK CPU per message, MySQL outbox staging and drain CPU, HTTP requests per 1,000 messages, driver memory, and same-driver commit regressions                     | Real cloud network delay, HTTPS encryption, cloud authentication, broker disk writes, rate limits, and real cloud ordering guarantees         |
| **Google Pub/Sub** | Local Cloud SDK emulator | PHP and Pub/Sub SDK CPU per message, MySQL outbox staging and drain CPU, HTTP requests per 1,000 messages, driver memory, and same-driver commit regressions                 | Real cloud network delay, HTTPS encryption, cloud authentication, broker disk writes, quotas, and real cloud ordering and delivery guarantees |

## Terminology

Primary metrics appear in the main table, while secondary metrics and environment metadata sit under `Details`.

- **100-byte JSON messages**: Tiny fixed messages chosen to measure Spoolrail and broker overhead without large-payload serialization noise.
- **Consume throughput, prefetch 10 / 100**: Messages per second handed off by a consumer when RabbitMQ pushes up to 10 or 100 unacknowledged messages ahead to keep the worker busy.
- **Publish latency, median / 95th percentile**: Time for RabbitMQ to confirm a single publish, showing the typical middle time (median) and the threshold 95% of publishes beat (catching tail spikes).
- **Outbox staging / drain throughput**: Messages per second inserted into MySQL `outbox_publications` (staging) and published out to the broker by `spoolrail:publish` (drain).
- **Handoff throughput**: Completed consumer handoffs per second, where each handoff receives a broker message, writes its idempotency lock, pushes a Laravel Queue job, and acknowledges the broker.
- **Per-subscription wait, 95th percentile**: Longest gap between consecutive handoffs within an active subscription for 95% of deliveries, measuring fairness across shared workers.
- **Consumer / Publisher PHP CPU per message (`µs/msg`)**: Microseconds of PHP CPU time spent per message, isolating Spoolrail and SDK cost from emulator speed.
- **HTTP requests per 1,000 messages**: Total HTTP calls the driver makes per 1,000 messages, tracking protocol efficiency.
- **Worker memory** and **Spoolrail + driver overhead (`MiB`)**: Real RAM charged by the OS (macOS physical footprint or Linux proportional set size), separating total worker memory from the memory added by loading Spoolrail and its driver over an idle Artisan process.
- **Limiter**: The component that saturated first during a separate unmeasured profiling pass (PHP worker, broker, Redis, MySQL, or emulator).
- **Median** and **Range**: The middle result across repeated runs alongside the lowest-to-highest spread.
- **Verdict** and **p-value**: `Faster`/`Smaller` or `Slower`/`Larger` requires `p <= 0.05` (low chance the difference is random noise), non-overlapping spread, clean checks, and an identified limiter.
