<?php

declare(strict_types=1);

use Cohete\Container\ContainerFactory;
use Cohete\Mcp\Error\Conflict;
use Cohete\Mcp\Error\NotFound;
use Cohete\Mcp\Examples\AuditLog;
use Cohete\Mcp\Examples\BarAlreadyExists;
use Cohete\Mcp\Examples\BarNotFound;
use Cohete\Mcp\Examples\BarRepository;
use Cohete\Mcp\Examples\FindBar;
use Cohete\Mcp\Examples\FollowLogs;
use Cohete\Mcp\Examples\ImportBars;
use Cohete\Mcp\Examples\PriceItem;
use Cohete\Mcp\Examples\TickLog;
use Cohete\Mcp\Examples\UiLogin;
use Cohete\Mcp\Examples\UiPage;
use Cohete\Mcp\Examples\RegisterBar;
use Cohete\Mcp\Examples\SessionCookieAuthenticator;
use Cohete\Mcp\Examples\UnpublishBar;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\FirstOfAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Runner\SecretsDestination;
use Cohete\Mcp\UseCaseModule;

require __DIR__ . '/../vendor/autoload.php';

/**
 * The container of the example app: the app's own definitions plus the library module.
 * The `http` options (and with them the network endpoints) only exist if a token is configured.
 *
 * Optional, to try the dashboard side (`GET /commands`, `POST /commands/{name}`):
 * - EXAMPLE_READER_TOKEN: a second Bearer, for a principal WITHOUT the `platform` role (it does not see `bar:unpublish`).
 * - EXAMPLE_OPERATOR_SESSION=<session id>:<csrf token> and EXAMPLE_PANEL_ORIGIN=https://panel.example: a live session
 *   cookie (`op_session`) of the example operator, as an app's login would have left it.
 * - EXAMPLE_AUDIT_FILE: where the OnInvoke hook appends one JSON line per invocation.
 *
 * The dashboard, `GET /ui` (`<cohete-commands>`): with EXAMPLE_OPERATOR_SESSION and EXAMPLE_PANEL_ORIGIN set to the
 * server's own origin (`http://127.0.0.1:8080`), open `/ui/login` (a stand-in for a real login) and you are in.
 */
return static function (?string $token = null): Psr\Container\ContainerInterface {
    $token ??= getenv('EXAMPLE_MCP_TOKEN') ?: null;
    $operator = new Principal('example-operator', 'Example operator', ['platform']);
    $tokens = $token === null ? [] : [$token => $operator];
    if (getenv('EXAMPLE_READER_TOKEN')) {
        $tokens[(string) getenv('EXAMPLE_READER_TOKEN')] = new Principal('example-reader', 'Example reader', ['reader']);
    }
    $sessions = [];
    if (getenv('EXAMPLE_OPERATOR_SESSION')) {
        [$sessionId, $csrf] = explode(':', (string) getenv('EXAMPLE_OPERATOR_SESSION'), 2) + [1 => ''];
        $sessions[$sessionId] = ['principal' => $operator, 'csrf' => $csrf];
    }
    $panelOrigin = getenv('EXAMPLE_PANEL_ORIGIN') ?: 'http://127.0.0.1';
    $lookup = static fn (string $id) => React\Promise\resolve($sessions[$id] ?? null);

    return ContainerFactory::create([
        BarRepository::class => new BarRepository(),
        TickLog::class => new TickLog(getenv('EXAMPLE_TICKS_FILE') ?: null),
        AuditLog::class => new AuditLog(getenv('EXAMPLE_AUDIT_FILE') ?: null),
        UiPage::class => new UiPage($lookup),
        UiLogin::class => new UiLogin(array_key_first($sessions)),
        ...UseCaseModule::definitions(
            handlers: [RegisterBar::class, FindBar::class, ImportBars::class, FollowLogs::class, UnpublishBar::class, PriceItem::class],
            http: $token === null ? null : new McpHttpOptions(
                // Each token identifies someone: the use cases get this Principal in their Invocation. Then the session
                // cookie of the dashboard (an async lookup, as a database would be): the first that recognizes the request.
                authenticator: new FirstOfAuthenticator(
                    new BearerTokenAuthenticator($tokens),
                    new SessionCookieAuthenticator('op_session', $lookup, $panelOrigin),
                ),
                allowedOrigins: [$panelOrigin],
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
            onInvoke: AuditLog::class,
        ),
    ]);
};
