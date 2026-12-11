<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use Evenement\EventEmitterTrait;
use PhpMcp\Schema\JsonRpc\Message;
use PhpMcp\Server\Contracts\ServerTransportInterface;
use PhpMcp\Server\Exception\TransportException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * MCP transport over SSE living INSIDE Cohete's HTTP server: same event loop, same port. It does not
 * open any socket; the HTTP handlers (`McpSseHandler`, `McpMessageHandler`) register clients and push
 * their messages here, and the responses go back down each client's SSE stream.
 */
final class SseTransport implements ServerTransportInterface, RequestScopedTransport, KnowsPrincipals
{
    use EventEmitterTrait;

    /** @var array<string, ThroughStream> */
    private array $streams = [];
    /** @var array<string, Principal> client id => who opened its stream */
    private array $principals = [];

    public function __construct(private readonly LoggerInterface $logger = new NullLogger())
    {
    }

    public function listen(): void
    {
        $this->emit('ready');
    }

    public function clientCount(): int
    {
        return count($this->streams);
    }

    public function registerClient(string $clientId, ThroughStream $stream, Principal $principal): void
    {
        $this->streams[$clientId] = $stream;
        $this->principals[$clientId] = $principal;

        $stream->on('close', function () use ($clientId): void {
            unset($this->streams[$clientId], $this->principals[$clientId]);
            $this->emit('client_disconnected', [$clientId, 'SSE stream closed']);
        });
        $stream->on('error', function (\Throwable $error) use ($clientId): void {
            unset($this->streams[$clientId], $this->principals[$clientId]);
            $this->emit('error', [new TransportException("SSE error: {$error->getMessage()}", 0, $error), $clientId]);
            $this->emit('client_disconnected', [$clientId, 'SSE stream error']);
        });

        $this->emit('client_connected', [$clientId]);
    }

    public function principalOf(string $sessionId): ?Principal
    {
        return $this->principals[$sessionId] ?? null;
    }

    public function isClientConnected(string $clientId): bool
    {
        return isset($this->streams[$clientId]);
    }

    /** A JSON-RPC message that arrived by POST. Each one runs in its own fiber (see Fibers). */
    public function handleIncomingMessage(Message $message, string $clientId): void
    {
        Fibers::spawn(fn () => $this->emit('message', [$message, $clientId]), $this->logger);
    }

    /** @param array<string, mixed> $context */
    public function sendMessage(Message $message, string $sessionId, array $context = []): PromiseInterface
    {
        $stream = $this->streams[$sessionId] ?? null;
        if ($stream === null) {
            return reject(new TransportException("Client '$sessionId' not connected."));
        }
        if (!$stream->isWritable()) {
            return reject(new TransportException("SSE stream of '$sessionId' not writable."));
        }
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return resolve(null);
        }

        $frame = "event: message\n";
        foreach (explode("\n", $json) as $line) {
            $frame .= "data: $line\n";
        }
        if ($stream->write($frame . "\n")) {
            return resolve(null);
        }
        $deferred = new Deferred();
        $stream->once('drain', static fn () => $deferred->resolve(null));

        return $deferred->promise();
    }

    /**
     * One stream per client: the progress of a request goes down the same stream as everything else.
     *
     * @return PromiseInterface<mixed>
     */
    public function sendForRequest(Message $message, string $sessionId, string|int $requestId): PromiseInterface
    {
        return $this->sendMessage($message, $sessionId);
    }

    public function close(): void
    {
        $streams = $this->streams;
        $this->streams = [];
        foreach ($streams as $stream) {
            $stream->close();
        }
        $this->emit('close', ['SseTransport closed.']);
        $this->removeAllListeners();
    }
}
