<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\HttpServer\HttpRequestHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/**
 * EXAMPLE ONLY, a stand-in for an app's real login: `GET /ui/login` hands out the cookie of the session configured in
 * EXAMPLE_OPERATOR_SESSION and goes back to `/ui`. Without that variable, 404.
 */
final class UiLogin implements HttpRequestHandler
{
    public function __construct(private readonly ?string $sessionId, private readonly string $cookieName = 'op_session')
    {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        if ($this->sessionId === null) {
            return new Response(404, ['Content-Type' => 'text/plain'], "Set EXAMPLE_OPERATOR_SESSION=<id>:<csrf> to try the dashboard.\n");
        }

        return new Response(303, [
            'Location' => '/ui',
            'Set-Cookie' => "{$this->cookieName}=" . rawurlencode($this->sessionId) . '; Path=/; HttpOnly; SameSite=Strict',
        ]);
    }
}
