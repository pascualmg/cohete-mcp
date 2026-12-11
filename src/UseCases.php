<?php

declare(strict_types=1);

namespace Cohete\Mcp;

use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\Transport\SseTransport;
use Cohete\Mcp\Transport\StdioTransport;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use Cohete\Mcp\Runner\SecretsDestination;
use Cohete\Mcp\Runner\UseCaseRunner;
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
     * @param (\Closure(\Throwable): ?\Cohete\Mcp\Error\UseCaseError)|null $errorMapper translates the app's own
     *        exceptions (EntradaNoValida, NoEncontrado...) into ValidationFailed, NotFound, Conflict, RuleViolated.
     *        Return null for "not mine": it becomes an InternalError (generic message, logged).
     * @param OnInvoke|null $onInvoke told how every invocation ended, in every channel (sanitized input): an audit line
     */
    public function __construct(
        private readonly ContainerInterface $container,
        array $handlers,
        ?\Closure $errorMapper = null,
        ?SecretsDestination $secrets = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly McpOptions $mcp = new McpOptions(),
        ?OnInvoke $onInvoke = null,
    ) {
        $this->catalog = new Catalog($handlers);
        $this->runner = new UseCaseRunner($container, $errorMapper, $secrets, $logger, $onInvoke);
    }

    public function catalog(): Catalog
    {
        return $this->catalog;
    }

    public function runner(): UseCaseRunner
    {
        return $this->runner;
    }

    /**
     * @param (\Closure(): void)|null $onFinish close pools and connections here, so the process can exit
     * @param Principal|\Closure|null $principal who runs the command, as the app resolves it (e.g. its own global option,
     *        removed from `$argv` before `run()`). null = nobody identified. A Closure returning a Principal, null or a
     *        PROMISE of one is resolved by `run()` inside its own `Loop::run()`: give a Closure when finding out takes
     *        I/O, never `await` it before `run()` (see ConsoleApplication).
     */
    public function console(string $program = 'bin/console', ?\Closure $onFinish = null, Principal|\Closure|null $principal = null): ConsoleApplication
    {
        return new ConsoleApplication($this->catalog, $this->runner, $program, onFinish: $onFinish, principal: $principal);
    }

    /**
     * MCP over stdio. Blocks until the client closes stdin. stdout is the protocol: logs go to stderr.
     * stdio has no authentication (it is a child process of its client): `$principal` is who the app says runs it.
     */
    public function serveStdio(?Principal $principal = null): void
    {
        McpServerFactory::create($this->catalog, $this->runner, $this->container, $this->logger, $this->mcp, $principal)
            ->serve(new StdioTransport());
    }

    /**
     * MCP over Streamable HTTP (the current transport), bound to a transport that Cohete's
     * `McpStreamableHttpHandler` feeds. No socket of its own. Normally built through UseCaseModule.
     */
    public function streamableTransport(int $maxSessions = 64): StreamableHttpTransport
    {
        $transport = new StreamableHttpTransport($this->logger, $maxSessions);
        McpServerFactory::create($this->catalog, $this->runner, $this->container, $this->logger, $this->mcp)->bind($transport);

        return $transport;
    }

    /**
     * LEGACY: MCP over the old two-endpoint SSE transport, bound to a transport that Cohete's HTTP handlers feed. No socket of its own.
     * Normally built through UseCaseModule.
     */
    public function sseTransport(): SseTransport
    {
        $transport = new SseTransport($this->logger);
        McpServerFactory::create($this->catalog, $this->runner, $this->container, $this->logger, $this->mcp)->bind($transport);

        return $transport;
    }
}
