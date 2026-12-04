<?php

declare(strict_types=1);

namespace Cohete\UseCase\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\UseCase\Mcp\SseTransport;
use PhpMcp\Schema\JsonRpc\Error;
use PhpMcp\Schema\JsonRpc\Parser;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/**
 * LEGACY transport (enable with `McpHttpOptions(legacySse: true)`).
 * `POST /mcp/message?clientId=...`: the client's JSON-RPC messages. The answer does not come in this
 * response (202) but down the client's SSE stream. Requires authentication.
 */
final class McpMessageHandler implements HttpRequestHandler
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
        $refusal = Guard::check($request, $this->options);
        if ($refusal !== null) {
            return $refusal;
        }

        $clientId = (string) ($request->getQueryParams()['clientId'] ?? '');
        if ($clientId === '') {
            return Guard::json(400, 'Missing clientId query parameter');
        }
        if (!$this->transport->isClientConnected($clientId)) {
            return Guard::json(404, 'Client not connected');
        }
        $body = (string) $request->getBody();
        if ($body === '') {
            return Guard::json(400, 'Empty request body');
        }

        try {
            $message = Parser::parse($body);
        } catch (\Throwable $e) {
            return new Response(400, ['Content-Type' => 'application/json'], json_encode(Error::forParseError('Invalid JSON-RPC: ' . $e->getMessage()), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }

        $this->transport->handleIncomingMessage($message, $clientId);

        return new Response(202, ['Content-Type' => 'text/plain'], 'Accepted');
    }
}
