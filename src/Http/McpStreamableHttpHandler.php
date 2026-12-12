<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use PhpMcp\Schema\JsonRpc\BatchRequest;
use PhpMcp\Schema\JsonRpc\Error;
use PhpMcp\Schema\JsonRpc\Message;
use PhpMcp\Schema\JsonRpc\Parser;
use PhpMcp\Schema\JsonRpc\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

/**
 * MCP Streamable HTTP: ONE endpoint, three methods.
 *
 * - POST: a JSON-RPC message (or batch). `initialize` opens a session and answers with `Mcp-Session-Id`;
 *   every later request must carry it. Only notifications: 202 without body. With requests, the answer
 *   is `application/json`, or a `text/event-stream` with the answer as one event when the client's
 *   `Accept` asks for it (only text/event-stream, or listed before application/json).
 * - GET: the session's standalone SSE stream (server to client). One per session.
 * - DELETE: closes the session.
 *
 * Same protection as the legacy SSE endpoints: Bearer required, Origin checked, sessions bounded. A session belongs
 * to the Principal that opened it: another principal's requests with its id get 404, as if it did not exist.
 *
 * Route: {"method": "GET POST DELETE", "path": "/mcp", "handler": "Cohete\\Mcp\\Http\\McpStreamableHttpHandler"}
 */
final class McpStreamableHttpHandler implements HttpRequestHandler
{
    private const SESSION_HEADER = 'Mcp-Session-Id';
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly StreamableHttpTransport $transport,
        private readonly McpHttpOptions $options,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        return Guard::withPrincipal($request, $this->options, fn (Principal $principal): ResponseInterface|PromiseInterface => match (strtoupper($request->getMethod())) {
            'POST' => $this->post($request, $principal),
            'GET' => $this->get($request, $principal),
            'DELETE' => $this->delete($request, $principal),
            default => Guard::json(405, 'Method not allowed', ['Allow' => 'GET, POST, DELETE']),
        });
    }

    /**
     * Closes the transport: every MCP session ends and php-mcp's session gc timer stops, so the event loop can end
     * (a test's, or a server shutting down on SIGTERM). Idempotent. Requests after it find no session.
     */
    public function close(): void
    {
        $this->transport->close();
    }

    /** @return ResponseInterface|PromiseInterface<ResponseInterface> */
    private function post(ServerRequestInterface $request, Principal $principal): ResponseInterface|PromiseInterface
    {
        $body = (string) $request->getBody();
        if ($body === '') {
            return Guard::json(400, 'Empty request body');
        }
        try {
            $message = Parser::parseRequestMessage($body);
        } catch (\Throwable $e) {
            return new Response(400, ['Content-Type' => 'application/json'], json_encode(Error::forParseError('Invalid JSON-RPC: ' . $e->getMessage()), self::JSON));
        }

        $isInitialize = $message instanceof Request && $message->method === 'initialize';
        $headers = [];
        if ($isInitialize) {
            $sessionId = $this->transport->openSession($principal);
            if ($sessionId === null) {
                return Guard::json(503, 'Too many MCP sessions');
            }
            $headers[self::SESSION_HEADER] = $sessionId;
        } else {
            $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
            if ($sessionId === '') {
                return Guard::json(400, 'Missing Mcp-Session-Id header');
            }
            if (!$this->transport->ownsSession($sessionId, $principal)) {
                return Guard::json(404, 'Unknown or expired session');
            }
        }

        $hasRequests = $message instanceof Request || ($message instanceof BatchRequest && $message->hasRequests());
        if (!$hasRequests) {
            $this->transport->dispatch($message, $sessionId, false);

            return new Response(202, $headers, '');
        }

        if ($this->wantsStream($request, $message)) {
            return $this->streamed($message, $sessionId, $headers, $isInitialize);
        }

        return $this->transport->dispatch($message, $sessionId, true)->then(function (?Message $reply) use ($headers, $isInitialize, $sessionId): ResponseInterface {
            $this->abandonFailedInitialize($isInitialize, $sessionId, $reply);

            return new Response(200, ['Content-Type' => 'application/json'] + $headers, json_encode($reply, self::JSON));
        });
    }

    /**
     * The answer as an SSE stream in the response of this POST: the progress of a streaming use case goes first,
     * as events, then the final response, and the stream ends. If the client drops the connection meanwhile, the
     * use case is cancelled (its Observable unsubscribed).
     *
     * @param array<string, string> $headers
     */
    private function streamed(Message $message, string $sessionId, array $headers, bool $isInitialize): ResponseInterface
    {
        $stream = new ThroughStream();
        $requestId = $message instanceof Request ? $message->id : null;
        $state = new \stdClass();
        $state->finished = false;
        if ($requestId !== null) {
            $this->transport->attachRequestStream($sessionId, $requestId, $stream);
        }
        $stream->on('close', function () use ($state, $sessionId, $requestId): void {
            if (!$state->finished && $requestId !== null) {
                $this->transport->abortRequest($sessionId, $requestId);
            }
        });

        $this->transport->dispatch($message, $sessionId, true)->then(function (?Message $reply) use ($stream, $state, $sessionId, $requestId, $isInitialize): void {
            $state->finished = true;
            if ($requestId !== null) {
                $this->transport->detachRequestStream($sessionId, $requestId);
            }
            $this->abandonFailedInitialize($isInitialize, $sessionId, $reply);
            if ($stream->isWritable()) {
                $stream->end("event: message\ndata: " . json_encode($reply, self::JSON) . "\n\n");
            }
        });

        return new Response(200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ] + $headers, $stream);
    }

    private function abandonFailedInitialize(bool $isInitialize, string $sessionId, ?Message $reply): void
    {
        if ($isInitialize && $reply instanceof Error) {
            $this->transport->closeSession($sessionId);
        }
    }

    private function get(ServerRequestInterface $request, Principal $principal): ResponseInterface
    {
        if (!str_contains(strtolower($request->getHeaderLine('Accept')), 'text/event-stream')) {
            return Guard::json(406, 'Accept must include text/event-stream');
        }
        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return Guard::json(400, 'Missing Mcp-Session-Id header');
        }
        if (!$this->transport->ownsSession($sessionId, $principal)) {
            return Guard::json(404, 'Unknown or expired session');
        }
        $stream = new ThroughStream();
        if (!$this->transport->attachStream($sessionId, $stream)) {
            return Guard::json(409, 'The session already has an open stream');
        }
        $keepalive = Loop::addPeriodicTimer($this->options->keepaliveSeconds, static function () use ($stream): void {
            if ($stream->isWritable()) {
                $stream->write(": keepalive\n\n");
            }
        });
        $stream->on('close', static fn () => Loop::cancelTimer($keepalive));

        return new Response(200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ], $stream);
    }

    private function delete(ServerRequestInterface $request, Principal $principal): ResponseInterface
    {
        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return Guard::json(400, 'Missing Mcp-Session-Id header');
        }
        if (!$this->transport->ownsSession($sessionId, $principal) || !$this->transport->closeSession($sessionId)) {
            return Guard::json(404, 'Unknown or expired session');
        }

        return new Response(204);
    }

    /**
     * SSE if the client asks for it alone, or lists it before application/json. A call that asks for progress
     * (`_meta.progressToken`) gets SSE whenever the client accepts it at all: JSON has no room for progress.
     */
    private function wantsStream(ServerRequestInterface $request, Message $message): bool
    {
        $accept = strtolower($request->getHeaderLine('Accept'));
        $sse = strpos($accept, 'text/event-stream');
        if ($sse === false) {
            return false;
        }
        if ($message instanceof Request && isset($message->params['_meta']['progressToken'])) {
            return true;
        }
        $json = strpos($accept, 'application/json');

        return $json === false || $sse < $json;
    }
}
