<?php

declare(strict_types=1);

namespace App\Benchmarks\Drivers;

use RuntimeException;
use Symfony\Component\Process\Process;

class HttpCountingProxy
{
    private const int MAX_BUFFER_BYTES = 4_194_304;

    private const int READ_CHUNK_BYTES = 65_536;

    private ?int $finalCount = null;

    private function __construct(
        private readonly Process $process,
        private readonly int $port,
    ) {}

    public function __destruct()
    {
        if ($this->finalCount === null && $this->process->isRunning()) {
            $this->stop();
        }
    }

    public static function start(
        string $upstreamHost,
        int $upstreamPort,
        ?string $basePath = null,
    ): self {
        $root = rtrim($basePath ?? dirname(__DIR__, 3), '/');
        $script = "$root/bin/http-counting-proxy.php";

        if (! is_file($script)) {
            throw new RuntimeException("HTTP counting proxy script [$script] does not exist.");
        }

        $process = new Process(
            [PHP_BINARY, $script, $upstreamHost, (string) $upstreamPort],
            $root,
            timeout: null,
        );
        $process->start();

        $deadline = hrtime(true) + 5_000_000_000;
        $port = null;

        while (hrtime(true) < $deadline) {
            if (preg_match('/^READY (\d+)$/m', $process->getOutput(), $matches) === 1) {
                $port = (int) $matches[1];

                break;
            }

            if (! $process->isRunning()) {
                throw new RuntimeException(
                    'HTTP counting proxy exited before becoming ready: '.trim($process->getErrorOutput().' '.$process->getOutput()),
                );
            }

            usleep(5_000);
        }

        if ($port === null) {
            $process->stop(0, SIGKILL);

            throw new RuntimeException(
                'Timed out waiting for HTTP counting proxy startup: '.trim($process->getErrorOutput().' '.$process->getOutput()),
            );
        }

        return new self($process, $port);
    }

    public function hostPort(): string
    {
        return "127.0.0.1:$this->port";
    }

    public function url(): string
    {
        return "http://127.0.0.1:$this->port";
    }

    public function stop(): int
    {
        if ($this->finalCount !== null) {
            return $this->finalCount;
        }

        if ($this->process->isRunning()) {
            $this->process->signal(SIGTERM);

            $deadline = hrtime(true) + 2_000_000_000;
            while ($this->process->isRunning() && hrtime(true) < $deadline) {
                usleep(5_000);
            }

            if ($this->process->isRunning()) {
                $this->process->stop(0, SIGKILL);
            }
        }

        $this->process->wait();
        $output = $this->process->getOutput();

        if (preg_match('/^COUNT (\d+)$/m', $output, $matches) === 1) {
            return $this->finalCount = (int) $matches[1];
        }

        $errors = trim($this->process->getErrorOutput());

        throw new RuntimeException(
            'HTTP counting proxy stopped without reporting a request count'.($errors !== '' ? ": $errors" : '.'),
        );
    }

    public static function serve(string $upstreamHost, int $upstreamPort): void
    {
        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($server === false) {
            throw new RuntimeException("Could not bind HTTP counting proxy socket: $errstr ($errno).");
        }

        stream_set_blocking($server, false);
        $socketName = stream_socket_get_name($server, false);

        if (! is_string($socketName) || ! str_contains($socketName, ':')) {
            fclose($server);

            throw new RuntimeException('Could not determine bound HTTP counting proxy port.');
        }

        $port = (int) substr($socketName, strrpos($socketName, ':') + 1);
        $stopping = false;

        if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            $stopHandler = static function () use (&$stopping): void {
                $stopping = true;
            };
            pcntl_signal(SIGTERM, $stopHandler);
            pcntl_signal(SIGINT, $stopHandler);
        }

        fwrite(STDOUT, "READY $port\n");
        fflush(STDOUT);

        /**
         * @var array<int, array{
         *     client: resource,
         *     upstream: resource,
         *     to_upstream: string,
         *     to_client: string,
         *     client_eof: bool,
         *     upstream_eof: bool,
         *     upstream_write_shutdown: bool,
         *     counter: HttpRequestCounter,
         * }> $connections
         */
        $connections = [];
        $completedRequests = 0;

        try {
            while (! $stopping) {
                $read = [$server];
                $write = [];
                $except = null;

                foreach ($connections as $connection) {
                    if (! $connection['client_eof'] && strlen($connection['to_upstream']) < self::MAX_BUFFER_BYTES) {
                        $read[] = $connection['client'];
                    }

                    if (! $connection['upstream_eof'] && strlen($connection['to_client']) < self::MAX_BUFFER_BYTES) {
                        $read[] = $connection['upstream'];
                    }

                    if ($connection['to_upstream'] !== '') {
                        $write[] = $connection['upstream'];
                    }

                    if ($connection['to_client'] !== '') {
                        $write[] = $connection['client'];
                    }
                }

                $ready = @stream_select($read, $write, $except, 0, 50_000);

                if ($ready === false || $ready === 0) {
                    continue;
                }

                if (in_array($server, $read, true)) {
                    while (($client = @stream_socket_accept($server, 0.0)) !== false) {
                        $upstream = @stream_socket_client(
                            "tcp://$upstreamHost:$upstreamPort",
                            $upstreamErrno,
                            $upstreamErrstr,
                            5.0,
                        );

                        if ($upstream === false) {
                            @fclose($client);

                            continue;
                        }

                        stream_set_blocking($client, false);
                        stream_set_blocking($upstream, false);

                        $connections[(int) $client] = [
                            'client' => $client,
                            'upstream' => $upstream,
                            'to_upstream' => '',
                            'to_client' => '',
                            'client_eof' => false,
                            'upstream_eof' => false,
                            'upstream_write_shutdown' => false,
                            'counter' => new HttpRequestCounter,
                        ];
                    }
                }

                foreach (array_keys($connections) as $id) {
                    $connection = &$connections[$id];
                    $broken = false;

                    if (in_array($connection['client'], $read, true)) {
                        $chunk = @fread($connection['client'], self::READ_CHUNK_BYTES);

                        if ($chunk === false) {
                            $broken = true;
                        } elseif ($chunk !== '') {
                            $connection['to_upstream'] .= $chunk;
                            $connection['counter']->feed($chunk);
                        } elseif (feof($connection['client'])) {
                            $connection['client_eof'] = true;
                        }
                    }

                    if (! $broken && in_array($connection['upstream'], $read, true)) {
                        $chunk = @fread($connection['upstream'], self::READ_CHUNK_BYTES);

                        if ($chunk === false) {
                            $broken = true;
                        } elseif ($chunk !== '') {
                            $connection['to_client'] .= $chunk;
                        } elseif (feof($connection['upstream'])) {
                            $connection['upstream_eof'] = true;
                        }
                    }

                    if (! $broken && $connection['to_upstream'] !== '' && in_array($connection['upstream'], $write, true)) {
                        $written = @fwrite($connection['upstream'], $connection['to_upstream']);

                        if ($written === false) {
                            $broken = true;
                        } elseif ($written > 0) {
                            $connection['to_upstream'] = substr($connection['to_upstream'], $written);
                        }
                    }

                    if (! $broken && $connection['to_client'] !== '' && in_array($connection['client'], $write, true)) {
                        $written = @fwrite($connection['client'], $connection['to_client']);

                        if ($written === false) {
                            $broken = true;
                        } elseif ($written > 0) {
                            $connection['to_client'] = substr($connection['to_client'], $written);
                        }
                    }

                    if (! $broken && $connection['client_eof'] && $connection['to_upstream'] === '' && ! $connection['upstream_write_shutdown']) {
                        @stream_socket_shutdown($connection['upstream'], STREAM_SHUT_WR);
                        $connection['upstream_write_shutdown'] = true;
                    }

                    $finished = $broken
                        || ($connection['upstream_eof'] && $connection['to_client'] === '');

                    unset($connection);

                    if ($finished) {
                        $completedRequests += $connections[$id]['counter']->count();
                        @fclose($connections[$id]['client']);
                        @fclose($connections[$id]['upstream']);
                        unset($connections[$id]);
                    }
                }
            }
        } finally {
            foreach ($connections as $connection) {
                $completedRequests += $connection['counter']->count();
                @fclose($connection['client']);
                @fclose($connection['upstream']);
            }

            @fclose($server);
            fwrite(STDOUT, "COUNT $completedRequests\n");
            fflush(STDOUT);
        }
    }
}
