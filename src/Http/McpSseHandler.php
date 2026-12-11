<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Transport\SseTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

/**
 * LEGACY transport (enable with `McpHttpOptions(legacySse: true)`).
 * `GET /mcp/sse`: opens the SSE stream. The first event, `endpoint`, tells the client where to POST.
 * Requires authentication (see McpHttpOptions).
 */
final class McpSseHandler implements HttpRequestHandler
{
    public function __construct(
        private readonly SseTransport $transport,
        private readonly McpHttpOptions $options,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        if (!$this->options->legacySse) {
            return Guard::json(404, 'Legacy SSE transport is disabled (McpHttpOptions::legacySse)');
        }

        return Guard::withPrincipal($request, $this->options, fn (Principal $principal): ResponseInterface|PromiseInterface => $this->serve($request, $principal));
    }

    /** @return ResponseInterface|PromiseInterface<ResponseInterface> */
    private function serve(ServerRequestInterface $request, Principal $principal): ResponseInterface|PromiseInterface
    {
        if ($this->transport->clientCount() >= $this->options->maxClients) {
            return Guard::json(503, 'Too many MCP clients connected');
        }

        $clientId = 'sse_' . bin2hex(random_bytes(16));
        $stream = new ThroughStream();
        $this->transport->registerClient($clientId, $stream, $principal);

        // Keepalive: proxies and Cloudflare cut idle connections.
        $keepalive = Loop::addPeriodicTimer($this->options->keepaliveSeconds, static function () use ($stream): void {
            if ($stream->isWritable()) {
                $stream->write(": keepalive\n\n");
            }
        });
        $stream->on('close', static fn () => Loop::cancelTimer($keepalive));

        // The `endpoint` event goes on the next tick, once the Response with the stream has been sent.
        Loop::futureTick(function () use ($clientId, $request, $stream): void {
            if (!$stream->isWritable()) {
                return;
            }
            $endpoint = $this->endpointUrl($request) . '?clientId=' . $clientId;
            $stream->write("event: endpoint\nid: init-$clientId\ndata: $endpoint\n\n");
        });

        return new Response(200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ], $stream);
    }

    private function endpointUrl(ServerRequestInterface $request): string
    {
        if ($this->options->publicBaseUrl !== null) {
            return rtrim($this->options->publicBaseUrl, '/') . $this->options->messagePath;
        }
        $uri = $request->getUri()->withPath($this->options->messagePath)->withQuery('')->withFragment('');
        if ($request->getHeaderLine('X-Forwarded-Proto') === 'https') {
            $uri = $uri->withScheme('https');
        }

        return (string) $uri;
    }
}
