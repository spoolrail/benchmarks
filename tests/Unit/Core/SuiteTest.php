<?php

declare(strict_types=1);

use App\Benchmarks\Core\Suite;

test('enumerates all supported benchmark suites with human labels', function (): void {
    expect(Suite::cases())->toBe([
        Suite::Throughput,
        Suite::Runtime,
        Suite::Resources,
        Suite::Memory,
        Suite::Outbox,
    ]);

    expect(Suite::Outbox->value)->toBe('outbox');
    expect(Suite::Outbox->label())->toBe('Outbox');
});
