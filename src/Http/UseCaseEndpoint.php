<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\HttpServer\HttpRequestHandler;
use Cohete\Mcp\Catalog;
use Cohete\Mcp\Channel;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Invocation;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Runner\Execution;
use Cohete\Mcp\Runner\Outcome;
use Cohete\Mcp\Runner\UseCaseRunner;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ThroughStream;

/**
 * Optional: `POST /usecases/{name}` with a JSON object as body runs a use case marked `http: true`.
 * 200 with the result; errors `{"error": {...}}` with status 400 / 404 / 409 / 422 / 500 by kind.
 * Requires authentication.
 *
 * Route (routes.json): {"method": "POST", "path": "/usecases/{name}", "handler": "Cohete\\Mcp\\Http\\UseCaseEndpoint"}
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
        $principal = Guard::authenticate($request, $this->options);
        if (!$principal instanceof Principal) {
            return $principal;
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

        return $this->execute($def, $input, str_contains(strtolower($request->getHeaderLine('Accept')), 'text/event-stream'), Invocation::of(Channel::Http, $principal));
    }

    /**
     * A use case that returns an Observable streams: the response starts with its first value, as NDJSON (one JSON
     * per line, `application/x-ndjson`) or, if the client asks `Accept: text/event-stream`, as SSE (`event: item`).
     * The last value is the result; it is not repeated. A failure after the first value is the last line
     * (`{"error": ...}` / `event: error`): the status was already sent. If the client drops the connection, the use
     * case is cancelled (its Observable unsubscribed). A use case that returns a promise answers as before.
     *
     * @param array<mixed> $input
     * @return PromiseInterface<ResponseInterface>
     */
    private function execute(Definition $def, array $input, bool $sse, Invocation $invocation): PromiseInterface
    {
        /** @var Deferred<ResponseInterface> $response */
        $response = new Deferred();
        $stream = null;
        /** @var Execution|null $execution */
        $execution = null;
        $frame = static fn (string $event, mixed $payload): string => $sse
            ? "event: $event\ndata: " . json_encode($payload ?? new \stdClass(), self::JSON) . "\n\n"
            : json_encode($event === 'item' ? ($payload ?? new \stdClass()) : $payload, self::JSON) . "\n";

        $onItem = static function (mixed $data) use (&$stream, &$execution, $response, $sse, $frame): void {
            if ($stream === null) {
                $stream = new ThroughStream();
                $stream->on('close', static fn () => $execution?->cancel());
                $response->resolve(new Response(200, [
                    'Content-Type' => $sse ? 'text/event-stream' : 'application/x-ndjson',
                    'Cache-Control' => 'no-cache',
                    'X-Accel-Buffering' => 'no',
                ], $stream));
            }
            $stream->write($frame('item', $data));
        };

        $execution = $this->runner->start($def, $input, null, $onItem, $invocation);
        $execution->outcome->then(
            function (Outcome $o) use (&$stream, $response, $sse, $frame): void {
                if ($stream === null) {
                    $response->resolve(new Response(200, ['Content-Type' => 'application/json'], json_encode($o->toPayload() ?? new \stdClass(), self::JSON)));

                    return;
                }
                $tail = $o->secretsFile !== null ? $frame('done', ['secrets_file' => $o->secretsFile]) : ($sse ? $frame('done', null) : '');
                $stream->end($tail);
            },
            function (\Throwable $e) use (&$stream, $response, $frame): void {
                $error = $this->runner->toError($e);
                if ($stream === null) {
                    $response->resolve($this->error($error));

                    return;
                }
                $stream->end($frame('error', ['error' => $error->toArray()]));
            },
        );

        return $response->promise();
    }

    private function error(\Throwable $e): ResponseInterface
    {
        $error = $this->runner->toError($e);

        return new Response($error->kind()->httpStatus(), ['Content-Type' => 'application/json'], json_encode(['error' => $error->toArray()], self::JSON));
    }
}
