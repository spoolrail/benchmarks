<?php

declare(strict_types=1);

use App\Benchmarks\Drivers\HttpCountingProxy;

require dirname(__DIR__).'/vendor/autoload.php';

$upstreamHost = $argv[1] ?? '';
$upstreamPort = isset($argv[2]) ? (int) $argv[2] : 0;

if ($upstreamHost === '' || $upstreamPort < 1 || $upstreamPort > 65_535) {
    fwrite(STDERR, "Usage: php bin/http-counting-proxy.php <host> <port>\n");

    exit(1);
}

HttpCountingProxy::serve($upstreamHost, $upstreamPort);
