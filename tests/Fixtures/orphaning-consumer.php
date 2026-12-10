<?php

declare(strict_types=1);

pcntl_async_signals(true);
pcntl_signal(SIGTERM, SIG_IGN);
$child = pcntl_fork();

if ($child === -1) {
    exit(1);
}

if ($child > 0) {
    pcntl_signal(SIGTERM, static function (): never {
        exit(0);
    });
}

$deadline = time() + 10;

while (time() < $deadline) {
    sleep(1);
}
