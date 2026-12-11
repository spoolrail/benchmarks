<?php

declare(strict_types=1);

use App\Benchmarks\Drivers\HttpCountingProxy;
use App\Benchmarks\Drivers\HttpRequestCounter;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Stream;
use Symfony\Component\Process\Process;

test('counts keep-alive content-length requests accurately across arbitrary byte boundaries', function (): void {
    // --- Arrange ---
    $bodyWithBlankLines = "line1\r\n\r\nPOST /fake HTTP/1.1\r\nHost: x\r\n\r\n";
    $stream =
        "POST /v1/projects/p/subscriptions/s:pull HTTP/1.1\r\n"
        ."Host: 127.0.0.1:8086\r\n"
        .'Content-Length: '.strlen($bodyWithBlankLines)."\r\n"
        ."\r\n"
        .$bodyWithBlankLines
        ."GET /health HTTP/1.1\r\n"
        ."Host: 127.0.0.1:8086\r\n"
        ."\r\n"
        ."POST /v1/projects/p/subscriptions/s:acknowledge HTTP/1.1\r\n"
        ."Host: 127.0.0.1:8086\r\n"
        ."Expect: 100-continue\r\n"
        ."Content-Length: 12\r\n"
        ."\r\n"
        .'{"ackIds":1}';

    $counter = new HttpRequestCounter;

    // --- Act ---
    for ($i = 0, $length = strlen($stream); $i < $length; $i++) {
        $counter->feed($stream[$i]);
    }

    // --- Assert ---
    expect($counter->count())->toBe(3);
});

test('counts chunked transfer-encoding requests with extensions and trailers on keep-alive streams', function (): void {
    // --- Arrange ---
    $stream =
        "POST / HTTP/1.1\r\n"
        ."Host: 127.0.0.1:4567\r\n"
        ."Transfer-Encoding: chunked\r\n"
        ."\r\n"
        ."5;ext=1\r\n"
        ."hello\r\n"
        ."6\r\n"
        ." world\r\n"
        ."0\r\n"
        ."X-Trailer: done\r\n"
        ."\r\n"
        ."POST / HTTP/1.1\r\n"
        ."Host: 127.0.0.1:4567\r\n"
        ."Transfer-Encoding: chunked\r\n"
        ."\r\n"
        ."2\r\n"
        ."ok\r\n"
        ."0\r\n"
        ."\r\n"
        ."DELETE /done HTTP/1.1\r\n"
        ."Host: 127.0.0.1:4567\r\n"
        ."\r\n";

    $counter = new HttpRequestCounter;

    // --- Act ---
    foreach (str_split($stream, 7) as $slice) {
        $counter->feed($slice);
    }

    // --- Assert ---
    expect($counter->count())->toBe(3);
});

test('proxies and counts real guzzle curl-multi http/1.1 keep-alive and chunked requests', function (): void {
    // --- Arrange ---
    $upstreamCode = <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$name = stream_socket_get_name($server, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
fwrite(STDOUT, "UPSTREAM $port\n");
fflush(STDOUT);
stream_set_blocking($server, false);
$clients = [];
$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
}
while (! $stop) {
    $read = [$server, ...array_values($clients)];
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 0, 50_000) <= 0) {
        continue;
    }
    if (in_array($server, $read, true)) {
        while (($conn = @stream_socket_accept($server, 0.0)) !== false) {
            stream_set_blocking($conn, true);
            $clients[(int) $conn] = $conn;
        }
    }
    foreach ($clients as $id => $conn) {
        if (! in_array($conn, $read, true)) {
            continue;
        }
        $headers = '';
        while (! str_contains($headers, "\r\n\r\n")) {
            $line = fgets($conn);
            if ($line === false) {
                fclose($conn);
                unset($clients[$id]);
                continue 2;
            }
            $headers .= $line;
        }
        $body = '';
        if (preg_match('/^Transfer-Encoding:\s*chunked/mi', $headers) === 1) {
            while (true) {
                $sizeLine = fgets($conn);
                $size = (int) hexdec(trim(explode(';', (string) $sizeLine, 2)[0]));
                if ($size === 0) {
                    fgets($conn);
                    break;
                }
                $rem = $size;
                while ($rem > 0) {
                    $chunk = fread($conn, $rem);
                    $body .= $chunk;
                    $rem -= strlen($chunk);
                }
                fread($conn, 2);
            }
        } elseif (preg_match('/^Content-Length:\s*(\d+)/mi', $headers, $m) === 1) {
            $rem = (int) $m[1];
            while ($rem > 0) {
                $chunk = fread($conn, $rem);
                $body .= $chunk;
                $rem -= strlen($chunk);
            }
        }
        $respBody = json_encode(['echo' => $body]);
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($respBody)."\r\nConnection: keep-alive\r\n\r\n".$respBody);
        fflush($conn);
    }
}
PHP;

    $upstream = new Process([PHP_BINARY, '-r', substr($upstreamCode, 6)], timeout: null);
    $upstream->start();

    $upstreamPort = null;
    $deadline = hrtime(true) + 5_000_000_000;
    while (hrtime(true) < $deadline) {
        if (preg_match('/^UPSTREAM (\d+)$/m', $upstream->getOutput(), $m) === 1) {
            $upstreamPort = (int) $m[1];
            break;
        }
        usleep(5_000);
    }
    expect($upstreamPort)->not->toBeNull();

    $proxy = HttpCountingProxy::start('127.0.0.1', (int) $upstreamPort);

    try {
        $multi = new CurlMultiHandler(['select_timeout' => 0.05]);
        $client = new Client([
            'base_uri' => $proxy->url(),
            'handler' => HandlerStack::create($multi),
        ]);

        // --- Act ---
        $first = $client->post('/first', ['body' => "payload-1\r\n\r\nembedded"]);
        $second = $client->post('/second', ['body' => 'payload-2']);

        $chunkedResource = fopen('php://temp', 'r+');
        expect($chunkedResource)->not->toBeFalse();
        fwrite($chunkedResource, 'chunked-payload');
        rewind($chunkedResource);
        $chunkedStream = new class($chunkedResource) extends Stream
        {
            public function getSize(): ?int
            {
                return null;
            }
        };
        $third = $client->post('/chunked', [
            'headers' => ['Transfer-Encoding' => 'chunked'],
            'body' => $chunkedStream,
        ]);

        $concurrent = Utils::unwrap([
            'a' => $client->postAsync('/async-a', ['body' => 'async-1']),
            'b' => $client->postAsync('/async-b', ['body' => 'async-2']),
        ]);

        $count = $proxy->stop();

        // --- Assert ---
        expect(json_decode((string) $first->getBody(), true))->toBe(['echo' => "payload-1\r\n\r\nembedded"]);
        expect(json_decode((string) $second->getBody(), true))->toBe(['echo' => 'payload-2']);
        expect(json_decode((string) $third->getBody(), true))->toBe(['echo' => 'chunked-payload']);
        expect(json_decode((string) $concurrent['a']->getBody(), true))->toBe(['echo' => 'async-1']);
        expect(json_decode((string) $concurrent['b']->getBody(), true))->toBe(['echo' => 'async-2']);
        expect($count)->toBe(5);
    } finally {
        $proxy->stop();
        $upstream->stop(1, SIGTERM);
    }
});
