<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

use Cohete\Mcp\Principal;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;

/** Authentication and Origin check shared by every HTTP endpoint of the library. */
final class Guard
{
    /** @return ResponseInterface|Principal the refusal, or who makes the request */
    public static function authenticate(ServerRequestInterface $request, McpHttpOptions $options): ResponseInterface|Principal
    {
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '' && !in_array($origin, $options->allowedOrigins, true)) {
            return self::json(403, 'Origin not allowed');
        }

        return $options->authenticator->authenticate($request) ?? self::json(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']);
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, string $message, array $headers = []): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', ...$headers], json_encode(['error' => $message], JSON_THROW_ON_ERROR));
    }
}
