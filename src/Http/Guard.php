<?php

declare(strict_types=1);

namespace Cohete\UseCase\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;

/** Authentication and Origin check shared by every HTTP endpoint of the library. */
final class Guard
{
    /** @return ResponseInterface|null the refusal, or null if the request may go on */
    public static function check(ServerRequestInterface $request, McpHttpOptions $options): ?ResponseInterface
    {
        $origin = $request->getHeaderLine('Origin');
        if ($origin !== '' && !in_array($origin, $options->allowedOrigins, true)) {
            return self::json(403, 'Origin not allowed');
        }
        if (!$options->authenticator->authenticate($request)) {
            return self::json(401, 'Unauthorized', ['WWW-Authenticate' => 'Bearer']);
        }

        return null;
    }

    /** @param array<string, string> $headers */
    public static function json(int $status, string $message, array $headers = []): ResponseInterface
    {
        return new Response($status, ['Content-Type' => 'application/json', ...$headers], json_encode(['error' => $message], JSON_THROW_ON_ERROR));
    }
}
