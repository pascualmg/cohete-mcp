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
 * MCP "Streamable HTTP" transport (the current one in the spec) living INSIDE Cohete's HTTP server: no
 * socket of its own. The HTTP handler opens sessions (`Mcp-Session-Id`), hands each JSON-RPC message
 * here and gets the response back as a promise; the handler decides whether it travels as plain JSON or
 * as a one-event SSE stream.
 *
 * Sessions are bounded (`maxSessions`) and expire after `sessionTtl` seconds of inactivity.
 */
final class StreamableHttpTransport implements ServerTransportInterface, RequestScopedTransport, KnowsPrincipals
{
    use EventEmitterTrait;

    /** @var array<string, float> session id => last activity (unix time) */
    private array $sessions = [];
    /** @var array<string, Principal|null> session id => who opened it */
    private array $principals = [];
    /** @var array<string, ThroughStream> standalone GET streams, one per session */
    private array $streams = [];
    /** @var array<string, ThroughStream> the SSE response of a POST in flight, by "session:request id" */
    private array $requestStreams = [];
    /** @var array<string, Deferred<Message>> */
    private array $pending = [];
    private bool $closed = false;

    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly int $maxSessions = 64,
        private readonly int $sessionTtl = 3600,
    ) {
    }

    public function listen(): void
    {
        $this->emit('ready');
    }

    public function sessionCount(): int
    {
        return count($this->sessions);
    }

    /** Opens a session for `$principal`, or null if the limit is reached (expired ones are dropped first). */
    public function openSession(?Principal $principal = null): ?string
    {
        $now = microtime(true);
        foreach ($this->sessions as $id => $last) {
            if ($now - $last > $this->sessionTtl) {
                $this->closeSession($id);
            }
        }
        if (count($this->sessions) >= $this->maxSessions) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $this->sessions[$id] = $now;
        $this->principals[$id] = $principal;
        $this->emit('client_connected', [$id]);

        return $id;
    }

    public function hasSession(string $id): bool
    {
        return isset($this->sessions[$id]);
    }

    /** The session exists AND was opened by this same principal. */
    public function ownsSession(string $id, ?Principal $principal): bool
    {
        if (!isset($this->sessions[$id])) {
            return false;
        }
        $owner = $this->principals[$id] ?? null;

        return $owner === null ? $principal === null : $owner->sameAs($principal);
    }

    public function principalOf(string $sessionId): ?Principal
    {
        return $this->principals[$sessionId] ?? null;
    }

    public function closeSession(string $id): bool
    {
        if (!isset($this->sessions[$id])) {
            return false;
        }
        unset($this->sessions[$id], $this->principals[$id]);
        $stream = $this->streams[$id] ?? null;
        unset($this->streams[$id]);
        $stream?->close();
        $this->emit('client_disconnected', [$id, 'Session closed']);

        return true;
    }

    /** One standalone GET stream per session. False if it already has one. */
    public function attachStream(string $sessionId, ThroughStream $stream): bool
    {
        if (isset($this->streams[$sessionId])) {
            return false;
        }
        $this->streams[$sessionId] = $stream;
        $stream->on('close', function () use ($sessionId, $stream): void {
            if (($this->streams[$sessionId] ?? null) === $stream) {
                unset($this->streams[$sessionId]);
            }
        });

        return true;
    }

    /** The SSE response of the POST that carries request `$requestId`: its progress is written there. */
    public function attachRequestStream(string $sessionId, string|int $requestId, ThroughStream $stream): void
    {
        $this->requestStreams["$sessionId:$requestId"] = $stream;
    }

    public function detachRequestStream(string $sessionId, string|int $requestId): void
    {
        unset($this->requestStreams["$sessionId:$requestId"]);
    }

    /** The connection of a request in flight dropped: whoever was working for it must stop. */
    public function abortRequest(string $sessionId, string|int $requestId): void
    {
        $this->detachRequestStream($sessionId, $requestId);
        $this->emit('request_aborted', [$sessionId, (string) $requestId]);
    }

    /** Progress and other messages of a request: its own SSE response, else the session's standalone stream, else nowhere. */
    public function sendForRequest(Message $message, string $sessionId, string|int $requestId): PromiseInterface
    {
        $stream = $this->requestStreams["$sessionId:$requestId"] ?? $this->streams[$sessionId] ?? null;
        if ($stream === null || !$stream->isWritable()) {
            return resolve(null);
        }
        $stream->write("event: message\ndata: " . json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n\n");

        return resolve(null);
    }

    /**
     * Hands a client message to the protocol, each one in its own fiber (see Fibers).
     *
     * @return PromiseInterface<Message|null> the response; null for a message that has none (notifications)
     */
    public function dispatch(Message $message, string $sessionId, bool $expectsResponse): PromiseInterface
    {
        $this->sessions[$sessionId] = microtime(true);
        $key = null;
        $promise = resolve(null);
        if ($expectsResponse) {
            $key = bin2hex(random_bytes(8));
            $this->pending[$key] = $deferred = new Deferred();
            $promise = $deferred->promise();
        }
        Fibers::spawn(fn () => $this->emit('message', [$message, $sessionId, ['request_key' => $key]]), $this->logger);

        return $promise;
    }

    /** @param array<string, mixed> $context */
    public function sendMessage(Message $message, string $sessionId, array $context = []): PromiseInterface
    {
        $key = $context['request_key'] ?? null;
        if (is_string($key) && isset($this->pending[$key])) {
            $deferred = $this->pending[$key];
            unset($this->pending[$key]);
            $deferred->resolve($message);

            return resolve(null);
        }
        $stream = $this->streams[$sessionId] ?? null;
        if ($stream === null || !$stream->isWritable()) {
            return reject(new TransportException("No open stream for session '$sessionId'."));
        }
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $stream->write("event: message\ndata: $json\n\n");

        return resolve(null);
    }

    /**
     * Closes every session and emits `close` (McpServer stops php-mcp's session gc timer on it). Idempotent: the second
     * call does nothing.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach (array_keys($this->sessions) as $id) {
            $this->closeSession($id);
        }
        $this->emit('close', ['StreamableHttpTransport closed.']);
        $this->removeAllListeners();
    }
}
