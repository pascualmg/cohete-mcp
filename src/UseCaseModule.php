<?php

declare(strict_types=1);

namespace Cohete\Mcp;

use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\SseTransport;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use Cohete\Mcp\Runner\SecretsDestination;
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
 *     GET POST DELETE /mcp  Cohete\Mcp\Http\McpStreamableHttpHandler   (the current MCP transport)
 *     GET  /mcp/sse        Cohete\Mcp\Http\McpSseHandler               (legacy, needs `legacySse: true`)
 *     POST /mcp/message    Cohete\Mcp\Http\McpMessageHandler           (legacy)
 *     GET  /commands        Cohete\Mcp\Http\CatalogEndpoint      (what this principal may run over HTTP, for a UI)
 *     POST /commands/{name} Cohete\Mcp\Http\UseCaseEndpoint      (runs one: only `http: true`, only if allowed)
 *
 * Without `http` options nothing network-facing is defined: console and stdio need none.
 * Call `$container->get(StreamableHttpTransport::class)` at boot to fail early on a wrong configuration.
 */
final class UseCaseModule
{
    /**
     * @param list<class-string> $handlers
     * @param (\Closure(\Throwable): ?\Cohete\Mcp\Error\UseCaseError)|null $errorMapper
     * @param OnInvoke|class-string<OnInvoke>|null $onInvoke the audit hook, or its class to take from the container
     * @return array<string, mixed>
     */
    public static function definitions(
        array $handlers,
        ?McpHttpOptions $http = null,
        McpOptions $mcp = new McpOptions(),
        ?\Closure $errorMapper = null,
        ?SecretsDestination $secrets = null,
        OnInvoke|string|null $onInvoke = null,
    ): array {
        $definitions = [
            UseCases::class => static fn (ContainerInterface $c): UseCases => new UseCases(
                $c,
                $handlers,
                $errorMapper,
                $secrets,
                $c->has(LoggerInterface::class) ? $c->get(LoggerInterface::class) : new \Psr\Log\NullLogger(),
                $mcp,
                is_string($onInvoke) ? $c->get($onInvoke) : $onInvoke,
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
