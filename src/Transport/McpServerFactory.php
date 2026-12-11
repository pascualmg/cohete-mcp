<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Catalog;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Runner\UseCaseRunner;
use PhpMcp\Schema\Implementation;
use PhpMcp\Schema\ServerCapabilities;
use PhpMcp\Server\Configuration;
use PhpMcp\Server\Session\ArraySessionHandler;
use PhpMcp\Server\Protocol;
use PhpMcp\Server\Server;
use PhpMcp\Server\Session\SessionManager;
use PhpMcp\Server\Session\SubscriptionManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;

/**
 * Assembles a php-mcp `Server` that serves the use cases. The one piece of the Server that is replaced
 * is the Dispatcher; the rest (sessions, protocol, JSON-RPC) is php-mcp's.
 *
 * Note: it uses the public constructors php-mcp marks `@internal` (the ServerBuilder only knows
 * handlers that are PHP methods, and ours come from a Catalog); that is why composer pins `~3.3.0`.
 */
final class McpServerFactory
{
    public static function create(
        Catalog $catalog,
        UseCaseRunner $runner,
        ContainerInterface $container,
        LoggerInterface $logger,
        McpOptions $options = new McpOptions(),
        ?Principal $principal = null,
    ): McpServer {
        $logger = new MinLevelLogger($logger);
        $loop = Loop::get();
        $configuration = new Configuration(
            serverInfo: Implementation::make($options->serverName, $options->serverVersion),
            capabilities: ServerCapabilities::make(tools: true, resources: false, prompts: false),
            logger: $logger,
            loop: $loop,
            cache: null,
            container: $container,
            paginationLimit: 1000,
            instructions: $options->instructions,
        );
        $sessions = new SessionManager(new ArraySessionHandler(3600), $logger, $loop, 3600);
        $registry = new UseCaseRegistry($logger, null);
        $subscriptions = new SubscriptionManager($logger);
        $dispatcher = new UseCaseDispatcher($configuration, $registry, $subscriptions, $catalog, $runner, $options->tools);
        // stdio: whoever launched the process, as the app says. Network transports replace it per session (McpServer::bind).
        $dispatcher->setPrincipals(static fn (?string $sessionId): ?Principal => $principal);
        $protocol = new Protocol($configuration, $registry, $sessions, $dispatcher, $subscriptions);

        return new McpServer(new Server($configuration, $registry, $protocol, $sessions), $dispatcher);
    }
}
