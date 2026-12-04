<?php

declare(strict_types=1);

namespace Cohete\UseCase;

use Cohete\UseCase\Console\ConsoleApplication;
use Cohete\UseCase\Mcp\McpOptions;
use Cohete\UseCase\Mcp\McpServerFactory;
use Cohete\UseCase\Mcp\SseTransport;
use Cohete\UseCase\Mcp\StdioTransport;
use Cohete\UseCase\Runner\SecretsDestination;
use Cohete\UseCase\Runner\UseCaseRunner;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Entry point: the use cases of an app and the adapters that expose them.
 *
 *     $useCases = new UseCases($container, [RegisterBar::class, ImportMenu::class]);
 *     exit($useCases->console()->run($argv));          // bin/console
 *     $useCases->serveStdio();                          // bin/mcp, for Claude Code (stdio)
 *     // SSE inside Cohete's HTTP server: see UseCaseModule.
 */
final class UseCases
{
    private readonly Catalog $catalog;
    private readonly UseCaseRunner $runner;

    /**
     * @param list<class-string> $handlers invokable classes with `#[UseCase]`
     * @param (\Closure(\Throwable): ?\Cohete\UseCase\Error\UseCaseError)|null $errorMapper translates the app's own
     *        exceptions (EntradaNoValida, NoEncontrado...) into ValidationFailed, NotFound, Conflict, RuleViolated.
     *        Return null for "not mine": it becomes an InternalError (generic message, logged).
     */
    public function __construct(
        private readonly ContainerInterface $container,
        array $handlers,
        ?\Closure $errorMapper = null,
        ?SecretsDestination $secrets = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly McpOptions $mcp = new McpOptions(),
    ) {
        $this->catalog = new Catalog($handlers);
        $this->runner = new UseCaseRunner($container, $errorMapper, $secrets, $logger);
    }

    public function catalog(): Catalog
    {
        return $this->catalog;
    }

    public function runner(): UseCaseRunner
    {
        return $this->runner;
    }

    /** @param (\Closure(): void)|null $onFinish close pools and connections here, so the process can exit */
    public function console(string $program = 'bin/console', ?\Closure $onFinish = null): ConsoleApplication
    {
        return new ConsoleApplication($this->catalog, $this->runner, $program, onFinish: $onFinish);
    }

    /** MCP over stdio. Blocks until the client closes stdin. stdout is the protocol: logs go to stderr. */
    public function serveStdio(): void
    {
        $server = McpServerFactory::create($this->catalog, $this->runner, $this->container, $this->logger, $this->mcp);
        $server->listen(new StdioTransport());
    }

    /**
     * MCP over SSE, bound to a transport that Cohete's HTTP handlers feed. No socket of its own.
     * Normally built through UseCaseModule.
     */
    public function sseTransport(): SseTransport
    {
        $transport = new SseTransport($this->logger);
        $server = McpServerFactory::create($this->catalog, $this->runner, $this->container, $this->logger, $this->mcp);
        $server->getProtocol()->bindTransport($transport);
        $server->getSessionManager()->startGcTimer();
        $transport->listen();

        return $transport;
    }
}
