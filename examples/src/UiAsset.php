<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\Mcp\Http\CommandsUi;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/** EXAMPLE: `GET /ui/cohete-commands.js`, the library's component served from where the package has it. */
final class UiAsset implements HttpRequestHandler
{
    private readonly string $source;

    public function __construct()
    {
        $this->source = (string) file_get_contents(CommandsUi::path()); // read once, at boot: it fails there if missing
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        $etag = '"' . hash('sha256', $this->source) . '"';
        if ($request->getHeaderLine('If-None-Match') === $etag) {
            return new Response(304, ['ETag' => $etag]);
        }

        return new Response(200, ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-cache', 'ETag' => $etag], $this->source);
    }
}
