<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\Mcp\Principal;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/** Authentication and Origin check shared by every HTTP endpoint of the library. */
final class Guard
{
    /**
     * Checks the Origin, asks the Authenticator who makes the request and, if someone, serves it with `$serve`.
     * A synchronous Authenticator gives a synchronous answer; one that answers with a promise, a promise. A refusal
     * (null, or a rejected promise) is 401; an Origin not allowed, 403.
     *
     * @param \Closure(Principal): (ResponseInterface|PromiseInterface<ResponseInterface>) $serve
     * @return ResponseInterface|PromiseInterface<ResponseInterface>
     */
    public static function withPrincipal(ServerRequestInterface $request, McpHttpOptions $options, \Closure $serve): ResponseInterface|PromiseInterface
    {
        $refused = self::refusedOrigin($request, $options);
        if ($refused !== null) {
            return $refused;
        }
        $answer = $options->authenticator->authenticate($request);
        if ($answer instanceof PromiseInterface) {
            return $answer->then(
                static fn (?Principal $p): ResponseInterface|PromiseInterface => $p === null ? self::unauthorized() : $serve($p),
                static fn (\Throwable $e): ResponseInterface => self::unauthorized(),
            );
        }

        return $answer === null ? self::unauthorized() : $serve($answer);
    }

    /**
     * The synchronous form, for a synchronous Authenticator: the refusal, or who makes the request.
     * An Authenticator that answers with a promise needs `withPrincipal()` (it throws here).
     */
    public static function authenticate(ServerRequestInterface $request, McpHttpOptions $options): ResponseInterface|Principal
    {
        $refused = self::refusedOrigin($request, $options);
        if ($refused !== null) {
            return $refused;
        }
        $answer = $options->authenticator->authenticate($request);
        if ($answer instanceof PromiseInterface) {
            throw new \LogicException('This Authenticator answers with a promise: use Guard::withPrincipal()');
        }

        return $answer ?? self::unauthorized();
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, string $message, array $headers = []): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', ...$headers], json_encode(['error' => $message], JSON_THROW_ON_ERROR));
    }

    private static function refusedOrigin(ServerRequestInterface $request, McpHttpOptions $options): ?ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');

        return $origin !== '' && !in_array($origin, $options->allowedOrigins, true) ? self::json(403, 'Origin not allowed') : null;
    }

    private static function unauthorized(): ResponseInterface
    {
        return self::json(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']);
    }
}
