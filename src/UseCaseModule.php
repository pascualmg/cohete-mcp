<?php

declare(strict_types=1);

namespace Cohete\UseCase;

use Cohete\UseCase\Http\McpHttpOptions;
use Cohete\UseCase\Mcp\McpOptions;
use Cohete\UseCase\Mcp\SseTransport;
use Cohete\UseCase\Mcp\StreamableHttpTransport;
use Cohete\UseCase\Runner\SecretsDestination;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * The container definitions that plug the library into a Cohete app. Spread them into
 * `ContainerFactory::create([...])`:
 *
 *     ContainerFactory::create([
 *         ...UseCaseModule::definitions(
 *             handlers: [RegisterBar::class],
 *             http: new McpHttpOptions(authenticator: BearerTokenAuthenticator::fromEnv('MCP_TOKEN')),
 *         ),
 *     ]);
 *
 * and add the routes (routes.json) of the handlers you want:
 *     GET POST DELETE /mcp  Cohete\UseCase\Http\McpStreamableHttpHandler   (the current MCP transport)
 *     GET  /mcp/sse        Cohete\UseCase\Http\McpSseHandler               (legacy, needs `legacySse: true`)
 *     POST /mcp/message    Cohete\UseCase\Http\McpMessageHandler           (legacy)
 *     POST /usecases/{name} Cohete\UseCase\Http\UseCaseEndpoint   (optional, only `http: true` use cases)
 *
 * Without `http` options nothing network-facing is defined: console and stdio need none.
 * Call `$container->get(StreamableHttpTransport::class)` at boot to fail early on a wrong configuration.
 */
final class UseCaseModule
{
    /**
     * @param list<class-string> $handlers
     * @param (\Closure(\Throwable): ?\Cohete\UseCase\Error\UseCaseError)|null $errorMapper
     * @return array<string, mixed>
     */
    public static function definitions(
        array $handlers,
        ?McpHttpOptions $http = null,
        McpOptions $mcp = new McpOptions(),
        ?\Closure $errorMapper = null,
        ?SecretsDestination $secrets = null,
    ): array {
        $definitions = [
            UseCases::class => static fn (ContainerInterface $c): UseCases => new UseCases(
                $c,
                $handlers,
                $errorMapper,
                $secrets,
                $c->has(LoggerInterface::class) ? $c->get(LoggerInterface::class) : new \Psr\Log\NullLogger(),
                $mcp,
            ),
            Catalog::class => static fn (ContainerInterface $c): Catalog => $c->get(UseCases::class)->catalog(),
            Runner\UseCaseRunner::class => static fn (ContainerInterface $c): Runner\UseCaseRunner => $c->get(UseCases::class)->runner(),
        ];

        if ($http !== null) {
            $definitions[McpHttpOptions::class] = $http;
            $definitions[StreamableHttpTransport::class] = static fn (ContainerInterface $c): StreamableHttpTransport => $c->get(UseCases::class)->streamableTransport($http->maxClients);
            $definitions[SseTransport::class] = static fn (ContainerInterface $c): SseTransport => $c->get(UseCases::class)->sseTransport();
        }

        return $definitions;
    }
}
