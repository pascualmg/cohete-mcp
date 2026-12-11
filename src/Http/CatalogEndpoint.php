<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\Mcp\Catalog;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Principal;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/**
 * `GET /commands`: the use cases THIS principal may run over HTTP, described for a UI (a dashboard builds its
 * menus, forms and result views from it). Only `http: true` use cases whose `roles` the principal satisfies: what is
 * not listed here, `POST /commands/{name}` (UseCaseEndpoint) answers as if it did not exist.
 *
 *     {"commands": [{"name", "description", "group", "readOnly", "destructive", "idempotent",
 *                    "confirm": null | {"field": "slug", "hint"} | {"field": null, "value": "<name>", "hint"},
 *                    "input": {JSON Schema}, "output": {JSON Schema} | null}, ...]}
 *
 * Sorted by name. Authenticated like every endpoint of the library; `Cache-Control: no-store` (it depends on who asks).
 *
 * Route: {"method": "GET", "path": "/commands", "handler": "Cohete\\Mcp\\Http\\CatalogEndpoint"}
 */
final class CatalogEndpoint implements HttpRequestHandler
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly McpHttpOptions $options,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        if (strtoupper($request->getMethod()) !== 'GET') {
            return Guard::json(405, 'Method not allowed', ['Allow' => 'GET']);
        }

        return Guard::withPrincipal($request, $this->options, fn (Principal $principal): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'Vary' => 'Authorization, Cookie'],
            json_encode(['commands' => array_map(
                static fn (Definition $d): array => $d->describe(),
                $this->catalog->exposedOverHttp($principal),
            )], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
    }
}
