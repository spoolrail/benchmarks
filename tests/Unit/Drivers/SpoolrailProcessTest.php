<?php

declare(strict_types=1);

use App\Benchmarks\Backends\BackendStore;
use App\Benchmarks\Drivers\SpoolrailProcess;
use App\Benchmarks\Environment\ProcessTelemetry;

test('rejects parent-only shutdown and kills orphaned descendants', function (): void {
    // --- Arrange ---
    $telemetry = new ProcessTelemetry;
    $process = SpoolrailProcess::startScript(
        base_path('tests/Fixtures/orphaning-consumer.php'),
        opcacheCli: false,
    );
    $pids = [];

    try {
        $deadline = hrtime(true) + 5_000_000_000;

        do {
            $pids = $process->snapshot()->pids();

            if (count($pids) === 2) {
                break;
            }

            usleep(10_000);
        } while (hrtime(true) < $deadline);

        expect($pids)->toHaveCount(2);

        // --- Act ---
        $result = $process->stopGracefully(timeoutSeconds: 0.5);

        // --- Assert ---
        expect($result->cleanExit)->toBeFalse();
        expect($result->orphansKilled)->toBeGreaterThanOrEqual(1);
        expect($telemetry->runningPids($pids))->toBe([]);
    } finally {
        foreach ($telemetry->runningPids($pids) as $pid) {
            posix_kill($pid, SIGKILL);
        }
    }
});

test('reports clean exit when process handles sigterm and exits zero', function (): void {
    // --- Arrange ---
    $script = tempnam(sys_get_temp_dir(), 'spoolrail-clean-');
    expect($script)->toBeString();
    file_put_contents($script, <<<'PHP'
<?php
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function (): never {
    exit(0);
});
echo "ready\n";
flush();
sleep(30);
PHP);

    $process = SpoolrailProcess::startScript($script, opcacheCli: false);

    try {
        $readySeconds = $process->waitForStdoutLine('ready', 5.0);

        // --- Act ---
        $result = $process->stopGracefully(5.0);

        // --- Assert ---
        expect($readySeconds)->toBeGreaterThanOrEqual(0.0);
        expect($result->cleanExit)->toBeTrue();
        expect($result->exitCode)->toBe(0);
        expect($result->orphansKilled)->toBe(0);
        expect($result->stdout)->toContain('ready');
    } finally {
        $process->forceKill();
        @unlink($script);
    }
});

test('waits for queue handoff and fails immediately when worker crashes', function (): void {
    // --- Arrange ---
    $aliveScript = tempnam(sys_get_temp_dir(), 'spoolrail-alive-');
    $crashScript = tempnam(sys_get_temp_dir(), 'spoolrail-crash-');
    expect($aliveScript)->toBeString();
    expect($crashScript)->toBeString();

    file_put_contents($aliveScript, "<?php sleep(30);\n");
    file_put_contents($crashScript, "<?php fwrite(STDERR, 'boom'); exit(1);\n");

    $backend = Mockery::mock(BackendStore::class);
    $backend->shouldReceive('queueLength')->with('default')->andReturn(0, 5);

    $aliveProcess = SpoolrailProcess::startScript($aliveScript, opcacheCli: false);
    $crashProcess = SpoolrailProcess::startScript($crashScript, opcacheCli: false);

    try {
        // --- Act ---
        $elapsed = $aliveProcess->waitForQueueHandoff($backend, 'default', 5, 5.0);

        // --- Assert ---
        expect($elapsed)->toBeGreaterThanOrEqual(0.0);

        $neverReadyBackend = Mockery::mock(BackendStore::class);
        $neverReadyBackend->shouldReceive('queueLength')->andReturn(0);

        expect(fn () => $crashProcess->waitForQueueHandoff($neverReadyBackend, 'default', 1, 5.0))
            ->toThrow(RuntimeException::class, 'stopped unexpectedly');
    } finally {
        $aliveProcess->forceKill();
        $crashProcess->forceKill();
        @unlink($aliveScript);
        @unlink($crashScript);
    }
});

test('tracks laravel log file growth since process start', function (): void {
    // --- Arrange ---
    $tempDir = sys_get_temp_dir().'/spoolrail-log-'.bin2hex(random_bytes(4));
    mkdir("$tempDir/storage/logs", 0o777, true);
    $logFile = "$tempDir/storage/logs/laravel.log";
    file_put_contents($logFile, "initial\n");

    $script = "$tempDir/sleep.php";
    file_put_contents($script, "<?php echo \"up\\n\"; flush(); sleep(30);\n");

    $process = SpoolrailProcess::startScript($script, opcacheCli: false, workingDirectory: $tempDir);

    try {
        $process->waitForStdoutLine('up', 5.0);
        expect($process->laravelLogDeltaBytes())->toBe(0);

        // --- Act ---
        file_put_contents($logFile, "error line\n", FILE_APPEND);

        // --- Assert ---
        expect($process->laravelLogDeltaBytes())->toBe(strlen("error line\n"));
    } finally {
        $process->forceKill();
        @unlink($logFile);
        @unlink($script);
        @rmdir("$tempDir/storage/logs");
        @rmdir("$tempDir/storage");
        @rmdir($tempDir);
    }
});
