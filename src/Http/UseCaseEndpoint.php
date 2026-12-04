<?php

declare(strict_types=1);

namespace Cohete\UseCase\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\UseCase\Catalog;
use Cohete\UseCase\Runner\Outcome;
use Cohete\UseCase\Runner\UseCaseRunner;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/**
 * Optional: `POST /usecases/{name}` with a JSON object as body runs a use case marked `http: true`.
 * 200 with the result; errors `{"error": {...}}` with status 400 / 404 / 409 / 422 / 500 by kind.
 * Requires authentication.
 *
 * Route (routes.json): {"method": "POST", "path": "/usecases/{name}", "handler": "Cohete\\UseCase\\Http\\UseCaseEndpoint"}
 */
final class UseCaseEndpoint implements HttpRequestHandler
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly Catalog $catalog,
        private readonly UseCaseRunner $runner,
        private readonly McpHttpOptions $options,
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        $refusal = Guard::check($request, $this->options);
        if ($refusal !== null) {
            return $refusal;
        }
        $def = $this->catalog->get($routeParams['name'] ?? '');
        if ($def === null || !$def->http) {
            return Guard::json(404, 'Unknown use case');
        }
        $raw = (string) $request->getBody();
        $input = $raw === '' ? [] : json_decode($raw, true);
        if (!is_array($input)) {
            return Guard::json(400, 'The body must be a JSON object');
        }

        return $this->runner->run($def, $input)->then(
            static fn (Outcome $o): ResponseInterface => new Response(200, ['Content-Type' => 'application/json'], json_encode($o->toPayload() ?? new \stdClass(), self::JSON)),
            fn (\Throwable $e): ResponseInterface => $this->error($e),
        );
    }

    private function error(\Throwable $e): ResponseInterface
    {
        $error = $this->runner->toError($e);

        return new Response($error->kind()->httpStatus(), ['Content-Type' => 'application/json'], json_encode(['error' => $error->toArray()], self::JSON));
    }
}
