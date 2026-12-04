<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

/** An MCP client over stdio, as Claude Code does it: a child process, JSON-RPC lines both ways. */
final class StdioSession
{
    /** @var resource */
    private $process;
    /** @var array<int, resource> */
    private array $pipes = [];
    private string $buffer = '';
    private int $nextId = 1;

    /** @param array<string, string> $env */
    public function __construct(array $env = [])
    {
        $root = dirname(__DIR__, 2);
        $process = proc_open(
            [PHP_BINARY, $root . '/examples/bin/mcp-stdio'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $this->pipes,
            $root,
            ['PATH' => (string) getenv('PATH')] + $env,
        );
        \assert(is_resource($process));
        $this->process = $process;
        stream_set_blocking($this->pipes[1], false);
        $this->request('initialize', ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit', 'version' => '1']]);
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    }

    /** @param array<string, mixed> $message */
    public function send(array $message): void
    {
        fwrite($this->pipes[0], json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }

    /** Sends a request and returns its id; the answer is read with readUntil(). @param array<string, mixed> $params */
    public function call(string $method, array $params = []): int
    {
        $id = $this->nextId++;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        return $id;
    }

    /** @param array<string, mixed> $params @return array<string, mixed> the response */
    public function request(string $method, array $params = []): array
    {
        $id = $this->call($method, $params);
        $messages = $this->readUntil(static fn (array $m) => ($m['id'] ?? null) === $id && !isset($m['method']));

        return end($messages);
    }

    /**
     * Reads messages from stdout until one satisfies the predicate. Returns all of them, in order.
     *
     * @param \Closure(array<string, mixed>): bool $until
     * @return list<array<string, mixed>>
     */
    public function readUntil(\Closure $until, float $timeout = 8.0): array
    {
        $messages = [];
        $deadline = microtime(true) + $timeout;
        while (microtime(true) < $deadline) {
            while (($pos = strpos($this->buffer, "\n")) !== false) {
                $line = substr($this->buffer, 0, $pos);
                $this->buffer = substr($this->buffer, $pos + 1);
                if ($line === '') {
                    continue;
                }
                $message = json_decode($line, true);
                \assert(is_array($message), "stdout must only carry JSON-RPC, got: $line");
                $messages[] = $message;
                if ($until($message)) {
                    return $messages;
                }
            }
            $read = [$this->pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 100_000) > 0) {
                $chunk = fread($this->pipes[1], 65536);
                if ($chunk === '' || $chunk === false) {
                    if (feof($this->pipes[1])) {
                        break;
                    }
                } else {
                    $this->buffer .= $chunk;
                }
            }
        }
        throw new \RuntimeException('Timed out waiting for the MCP server. Read so far: ' . json_encode($messages));
    }

    public function close(): void
    {
        @fclose($this->pipes[0]);
        @proc_terminate($this->process);
        @proc_close($this->process);
    }
}
