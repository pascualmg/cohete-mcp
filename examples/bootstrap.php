<?php

declare(strict_types=1);

use Cohete\Container\ContainerFactory;
use Cohete\Mcp\Error\Conflict;
use Cohete\Mcp\Error\NotFound;
use Cohete\Mcp\Examples\BarAlreadyExists;
use Cohete\Mcp\Examples\BarNotFound;
use Cohete\Mcp\Examples\BarRepository;
use Cohete\Mcp\Examples\FindBar;
use Cohete\Mcp\Examples\FollowLogs;
use Cohete\Mcp\Examples\ImportBars;
use Cohete\Mcp\Examples\TickLog;
use Cohete\Mcp\Examples\RegisterBar;
use Cohete\Mcp\Examples\UnpublishBar;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Runner\SecretsDestination;
use Cohete\Mcp\UseCaseModule;

require __DIR__ . '/../vendor/autoload.php';

/**
 * The container of the example app: the app's own definitions plus the library module.
 * The `http` options (and with them the SSE endpoints) only exist if a token is configured.
 */
return static function (?string $token = null): Psr\Container\ContainerInterface {
    $token ??= getenv('EXAMPLE_MCP_TOKEN') ?: null;

    return ContainerFactory::create([
        BarRepository::class => new BarRepository(),
        TickLog::class => new TickLog(getenv('EXAMPLE_TICKS_FILE') ?: null),
        ...UseCaseModule::definitions(
            handlers: [RegisterBar::class, FindBar::class, ImportBars::class, FollowLogs::class, UnpublishBar::class],
            http: $token === null ? null : new McpHttpOptions(
                // The token identifies someone: the use cases get this Principal in their Invocation.
                authenticator: new BearerTokenAuthenticator([$token => new Principal('example-operator', 'Example operator', ['platform'])]),
                maxClients: (int) (getenv('EXAMPLE_MCP_MAX_CLIENTS') ?: 64),
                legacySse: getenv('EXAMPLE_LEGACY_SSE') === '1',
            ),
            // EXAMPLE_MCP_TOOLS=bar_find restricts the tools exposed over MCP (comma-separated).
            mcp: new McpOptions(
                serverName: 'cohete-mcp-example',
                serverVersion: '0.1.0',
                tools: getenv('EXAMPLE_MCP_TOOLS') ? explode(',', (string) getenv('EXAMPLE_MCP_TOOLS')) : null,
            ),
            // The app's exceptions -> the four families every adapter understands.
            errorMapper: static fn (Throwable $e) => match (true) {
                $e instanceof BarAlreadyExists => new Conflict($e->getMessage(), ['slug' => 'Already taken'], 'slug_taken'),
                $e instanceof BarNotFound => new NotFound($e->getMessage(), ['slug' => 'Not found']),
                default => null,
            },
            secrets: SecretsDestination::inDirectory(getenv('EXAMPLE_SECRETS_DIR') ?: sys_get_temp_dir() . '/cohete-mcp-example'),
        ),
    ]);
};
