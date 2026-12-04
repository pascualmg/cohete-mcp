<?php

declare(strict_types=1);

namespace Cohete\UseCase\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\UseCase\Mcp\StreamableHttpTransport;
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
 * Same protection as the legacy SSE endpoints: Bearer required, Origin checked, sessions bounded.
 *
 * Route: {"method": "GET POST DELETE", "path": "/mcp", "handler": "Cohete\\UseCase\\Http\\McpStreamableHttpHandler"}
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
        $refusal = Guard::check($request, $this->options);
        if ($refusal !== null) {
            return $refusal;
        }

        return match (strtoupper($request->getMethod())) {
            'POST' => $this->post($request),
            'GET' => $this->get($request),
            'DELETE' => $this->delete($request),
            default => Guard::json(405, 'Method not allowed', ['Allow' => 'GET, POST, DELETE']),
        };
    }

    /** @return ResponseInterface|PromiseInterface<ResponseInterface> */
    private function post(ServerRequestInterface $request): ResponseInterface|PromiseInterface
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
            $sessionId = $this->transport->openSession();
            if ($sessionId === null) {
                return Guard::json(503, 'Too many MCP sessions');
            }
            $headers[self::SESSION_HEADER] = $sessionId;
        } else {
            $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
            if ($sessionId === '') {
                return Guard::json(400, 'Missing Mcp-Session-Id header');
            }
            if (!$this->transport->hasSession($sessionId)) {
                return Guard::json(404, 'Unknown or expired session');
            }
        }

        $hasRequests = $message instanceof Request || ($message instanceof BatchRequest && $message->hasRequests());
        $answer = $this->transport->dispatch($message, $sessionId, $hasRequests);
        if (!$hasRequests) {
            return new Response(202, $headers, '');
        }

        return $this->wantsStream($request)
            ? $this->streamed($answer, $headers, $isInitialize ? $sessionId : null)
            : $answer->then(function (?Message $reply) use ($headers, $isInitialize, $sessionId): ResponseInterface {
                $this->abandonFailedInitialize($isInitialize, $sessionId, $reply);

                return new Response(200, ['Content-Type' => 'application/json'] + $headers, json_encode($reply, self::JSON));
            });
    }

    /**
     * @param PromiseInterface<Message|null> $answer
     * @param array<string, string> $headers
     */
    private function streamed(PromiseInterface $answer, array $headers, ?string $initializingSession): ResponseInterface
    {
        $stream = new ThroughStream();
        $answer->then(function (?Message $reply) use ($stream, $initializingSession): void {
            if ($initializingSession !== null) {
                $this->abandonFailedInitialize(true, $initializingSession, $reply);
            }
            $stream->end("event: message\ndata: " . json_encode($reply, self::JSON) . "\n\n");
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

    private function get(ServerRequestInterface $request): ResponseInterface
    {
        if (!str_contains(strtolower($request->getHeaderLine('Accept')), 'text/event-stream')) {
            return Guard::json(406, 'Accept must include text/event-stream');
        }
        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return Guard::json(400, 'Missing Mcp-Session-Id header');
        }
        if (!$this->transport->hasSession($sessionId)) {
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

    private function delete(ServerRequestInterface $request): ResponseInterface
    {
        $sessionId = $request->getHeaderLine(self::SESSION_HEADER);
        if ($sessionId === '') {
            return Guard::json(400, 'Missing Mcp-Session-Id header');
        }
        if (!$this->transport->closeSession($sessionId)) {
            return Guard::json(404, 'Unknown or expired session');
        }

        return new Response(204);
    }

    /** SSE only if the client asks for it alone, or lists it before application/json. */
    private function wantsStream(ServerRequestInterface $request): bool
    {
        $accept = strtolower($request->getHeaderLine('Accept'));
        $sse = strpos($accept, 'text/event-stream');
        if ($sse === false) {
            return false;
        }
        $json = strpos($accept, 'application/json');

        return $json === false || $sse < $json;
    }
}
