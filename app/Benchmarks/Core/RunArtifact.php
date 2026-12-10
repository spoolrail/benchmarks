<?php

declare(strict_types=1);

namespace App\Benchmarks\Core;

use InvalidArgumentException;

readonly class RunArtifact
{
    /**
     * @param  array<string, mixed>  $environment
     * @param  list<array<string, mixed>>  $runs
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>|null  $limiterProfile
     * @param  list<string>  $notes
     */
    public function __construct(
        public Suite $suite,
        public Driver $driver,
        public ?string $label,
        public bool $quick,
        public string $startedAt,
        public string $finishedAt,
        public array $environment,
        public RunConfig $config,
        public array $runs,
        public array $summary,
        public VerificationReport $verification,
        public ?array $limiterProfile = null,
        public string $scopeStatement = '',
        public array $notes = [],
    ) {}

    /**
     * Serialize a single comparison slot for temporary subprocess handoff.
     *
     * @return array<string, mixed>
     */
    public function toSlotArray(): array
    {
        return [
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'environment' => $this->environment,
            'runs' => $this->runs,
            'summary' => $this->summary,
            'gates' => array_map(
                static fn (VerificationGate $gate): array => [
                    'name' => $gate->name,
                    'passed' => $gate->passed,
                    'detail' => $gate->detail,
                    'fatal' => $gate->fatal,
                ],
                $this->verification->gates,
            ),
            'limiter_profile' => $this->limiterProfile,
            'scope_statement' => $this->scopeStatement,
            'notes' => $this->notes,
        ];
    }

    /**
     * Hydrate a RunArtifact returned from an isolated comparison slot subprocess.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromSlotArray(array $data, RunConfig $config): self
    {
        $startedAt = is_string($data['started_at'] ?? null) ? $data['started_at'] : '';
        $finishedAt = is_string($data['finished_at'] ?? null) ? $data['finished_at'] : '';
        $environment = is_array($data['environment'] ?? null) ? $data['environment'] : [];
        $rawRuns = is_array($data['runs'] ?? null) ? $data['runs'] : [];
        $summary = is_array($data['summary'] ?? null) ? $data['summary'] : [];
        $rawGates = is_array($data['gates'] ?? null) ? $data['gates'] : [];
        $limiterProfile = is_array($data['limiter_profile'] ?? null) ? $data['limiter_profile'] : null;
        $scopeStatement = is_string($data['scope_statement'] ?? null) ? $data['scope_statement'] : '';
        $rawNotes = is_array($data['notes'] ?? null) ? $data['notes'] : [];

        $runs = [];
        foreach ($rawRuns as $run) {
            if (! is_array($run)) {
                throw new InvalidArgumentException('Slot run entry must be an array.');
            }
            /** @var array<string, mixed> $run */
            $runs[] = $run;
        }

        $gates = [];
        foreach ($rawGates as $gate) {
            if (! is_array($gate) || ! is_string($gate['name'] ?? null) || ! is_bool($gate['passed'] ?? null)) {
                throw new InvalidArgumentException('Invalid slot verification gate.');
            }
            $gates[] = new VerificationGate(
                name: $gate['name'],
                passed: $gate['passed'],
                detail: is_string($gate['detail'] ?? null) ? $gate['detail'] : '',
                fatal: is_bool($gate['fatal'] ?? null) ? $gate['fatal'] : true,
            );
        }

        $notes = [];
        foreach ($rawNotes as $note) {
            if (is_string($note)) {
                $notes[] = $note;
            }
        }

        /** @var array<string, mixed> $environment */
        /** @var array<string, mixed> $summary */
        /** @var array<string, mixed>|null $limiterProfile */
        return new self(
            suite: $config->suite,
            driver: $config->driver,
            label: $config->label,
            quick: $config->quick,
            startedAt: $startedAt,
            finishedAt: $finishedAt,
            environment: $environment,
            config: $config,
            runs: $runs,
            summary: $summary,
            verification: new VerificationReport($gates),
            limiterProfile: $limiterProfile,
            scopeStatement: $scopeStatement,
            notes: $notes,
        );
    }
}
