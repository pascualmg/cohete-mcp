<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Integration;

/** Starts the real example server (examples/serve.php) as a child process on a free port. */
trait StartsExampleServer
{
    private const TOKEN = 'integration-test-token-0123456789';

    /** @var array<int, resource> */
    private array $processes = [];
    private string $secretsDir;

    protected function setUp(): void
    {
        $this->secretsDir = sys_get_temp_dir() . '/cohete-usecase-e2e-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        foreach (glob($this->secretsDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->secretsDir);
    }

    /** Starts examples/serve.php on a free port and waits until it listens. @param array<string, string> $env */
    private function startServer(array $env = []): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/serve.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH'), 'HOST' => '127.0.0.1', 'PORT' => (string) $port, 'EXAMPLE_SECRETS_DIR' => $this->secretsDir] + $env,
        );
        $this->assertIsResource($process);
        $this->processes[] = $process;

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return "http://127.0.0.1:$port";
            }
            usleep(100_000);
        }
        $this->fail('The example server did not start');
    }
}
