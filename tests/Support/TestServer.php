<?php

declare(strict_types=1);

namespace MxPackages\Tests\Support;

/**
 * Встроенный сервер PHP с роутером tests/Http/server.php.
 */
final class TestServer
{
    /** @var string */
    public $base;

    /** @var resource */
    private $process;

    public function __construct()
    {
        $port = random_int(20000, 40000);
        $this->base = "http://127.0.0.1:{$port}";
        $null = ['file', '/dev/null', 'w'];
        $this->process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", dirname(__DIR__) . '/Http/server.php'], [1 => $null, 2 => $null], $pipes);
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
            usleep(100000);
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
