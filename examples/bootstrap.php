<?php

declare(strict_types=1);

use Cohete\Container\ContainerFactory;
use Cohete\UseCase\Error\Conflict;
use Cohete\UseCase\Error\NotFound;
use Cohete\UseCase\Examples\BarAlreadyExists;
use Cohete\UseCase\Examples\BarNotFound;
use Cohete\UseCase\Examples\BarRepository;
use Cohete\UseCase\Examples\FindBar;
use Cohete\UseCase\Examples\RegisterBar;
use Cohete\UseCase\Http\McpHttpOptions;
use Cohete\UseCase\Mcp\BearerTokenAuthenticator;
use Cohete\UseCase\Mcp\McpOptions;
use Cohete\UseCase\Runner\SecretsDestination;
use Cohete\UseCase\UseCaseModule;

require __DIR__ . '/../vendor/autoload.php';

/**
 * The container of the example app: the app's own definitions plus the library module.
 * The `http` options (and with them the SSE endpoints) only exist if a token is configured.
 */
return static function (?string $token = null): Psr\Container\ContainerInterface {
    $token ??= getenv('EXAMPLE_MCP_TOKEN') ?: null;

    return ContainerFactory::create([
        BarRepository::class => new BarRepository(),
        ...UseCaseModule::definitions(
            handlers: [RegisterBar::class, FindBar::class],
            http: $token === null ? null : new McpHttpOptions(
                authenticator: new BearerTokenAuthenticator($token),
                maxClients: (int) (getenv('EXAMPLE_MCP_MAX_CLIENTS') ?: 64),
                legacySse: getenv('EXAMPLE_LEGACY_SSE') === '1',
            ),
            // EXAMPLE_MCP_TOOLS=bar_find restricts the tools exposed over MCP (comma-separated).
            mcp: new McpOptions(
                serverName: 'cohete-usecase-example',
                serverVersion: '0.1.0',
                tools: getenv('EXAMPLE_MCP_TOOLS') ? explode(',', (string) getenv('EXAMPLE_MCP_TOOLS')) : null,
            ),
            // The app's exceptions -> the four families every adapter understands.
            errorMapper: static fn (Throwable $e) => match (true) {
                $e instanceof BarAlreadyExists => new Conflict($e->getMessage(), ['slug' => 'Already taken'], 'slug_taken'),
                $e instanceof BarNotFound => new NotFound($e->getMessage(), ['slug' => 'Not found']),
                default => null,
            },
            secrets: SecretsDestination::inDirectory(getenv('EXAMPLE_SECRETS_DIR') ?: sys_get_temp_dir() . '/cohete-usecase-example'),
        ),
    ]);
};
