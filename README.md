# cohete/usecase

Declare a DDD use case **once**; get a **console command**, an **MCP tool** (stdio and SSE, inside Cohete's own HTTP server) and, optionally, an **HTTP endpoint**. Async on ReactPHP, no code generation, no build.

```php
#[UseCase(name: 'bar:register', description: 'Registers a bar', result: BarRegistered::class)]
final class RegisterBar
{
    public function __invoke(RegisterBarInput $in): PromiseInterface { /* ... */ }
}
```

```
$ bin/console bar:register --slug my-bar --name "My Bar" --plan pro --secrets-file /run/secrets/my-bar.txt --json
$ claude mcp add bars -- php bin/mcp-stdio                    # same use case, as an MCP tool
$ curl -N -H "Authorization: Bearer $TOKEN" https://app/mcp/sse   # and over SSE, authenticated
```

## What it solves

Every app ends up with a hand-written `bin/console` (option parsing, `--json`, error formatting, secrets to a file) and, now, an MCP server that repeats the same input description for a model. This library derives all of it from the use case:

| From | You get |
|------|---------|
| the input DTO (types, `?T`, defaults, enums, `#[Field]`) | the JSON Schema of the MCP tool, the console options and `--help`, and the validation (errors per field) |
| `#[UseCase]` on the invokable handler | the console command name, the MCP tool, the optional HTTP endpoint |
| `#[Secret]` on a result property | the value never reaches stdout, the MCP response, the HTTP response or the logs: it goes to a 0600 file |
| `UseCaseError` (`ValidationFailed`, `NotFound`, `Conflict`, `RuleViolated`) | the same error in every channel: exit code, MCP `isError` result, HTTP status |

## Installation (5 minutes)

```bash
composer require cohete/usecase     # needs cohete/framework ^0.2
```

**1. The input DTO** (this is the single source of truth):

```php
final readonly class RegisterBarInput
{
    public function __construct(
        #[Field(description: 'URL slug, unique', minLength: 3, maxLength: 40, pattern: '^[a-z0-9-]+$')]
        public string $slug,
        public string $name,
        public Plan $plan = Plan::Free,                     // backed enum -> "enum": ["free","pro"]
        #[Field(items: 'string')] public array $tags = [],  // list of strings
    ) {}
}
```

Supported: `string`, `int`, `float`, `bool`, `array` (with `#[Field(items: ...)]`), backed enums, `DateTimeInterface`, nested DTOs. `?T` or a default makes it optional.

**2. The use case**: an invokable class with `#[UseCase]` returning a promise (or a plain value). Domain failures: reject with `NotFound`, `Conflict`, `RuleViolated`, `ValidationFailed`, or let your own exceptions through and map them (step 3).

**3. Wire it** in your container (`bootstrap`) and add the consoles:

```php
$container = ContainerFactory::create([
    ...UseCaseModule::definitions(
        handlers: [RegisterBar::class, FindBar::class],
        http: new McpHttpOptions(authenticator: BearerTokenAuthenticator::fromEnv('MCP_TOKEN')), // omit: no network endpoints
        mcp: new McpOptions(serverName: 'my-app', tools: ['bar_find']),                          // allowlist; null = all `mcp: true`
        errorMapper: fn (Throwable $e) => match (true) {                                         // your exceptions -> the four families
            $e instanceof SlugTaken => new Conflict($e->getMessage(), ['slug' => 'Taken'], 'slug_taken'),
            default => null,
        },
        secrets: SecretsDestination::inDirectory('/var/lib/app/secrets'),
    ),
]);
```

```php
// bin/console
exit($container->get(UseCases::class)->console()->run($argv));

// bin/mcp-stdio  (Claude Code: `claude mcp add app -- php bin/mcp-stdio`)
$container->get(UseCases::class)->serveStdio();
```

```jsonc
// routes.json: SSE inside Cohete's HTTP server (same loop, same port)
{"method": "GET",  "path": "/mcp/sse",         "handler": "Cohete\\UseCase\\Http\\McpSseHandler"},
{"method": "POST", "path": "/mcp/message",     "handler": "Cohete\\UseCase\\Http\\McpMessageHandler"},
{"method": "POST", "path": "/usecases/{name}", "handler": "Cohete\\UseCase\\Http\\UseCaseEndpoint"}   // optional: only `http: true` use cases
```

A complete, runnable app is in [`examples/`](examples): `php examples/bin/console --help`, `php examples/bin/mcp-stdio`, `EXAMPLE_MCP_TOKEN=$(openssl rand -hex 32) php examples/serve.php`.

## Console

`bin/console <name> --option value [--json] [--help]`. Options are the kebab-case of the DTO properties (`barSlug` and `bar_slug` give `--bar-slug`). Booleans: `--flag`, `--no-flag`. Lists: `--tag a --tag b` or `--tag a,b`. Objects: JSON. stdout carries only the result; errors go to stderr (JSON with `--json`).

| Exit | Meaning |
|------|---------|
| 0 | ok |
| 1 | unexpected error (generic message; the real one is logged) |
| 2 | invalid input, with the field (`--slug: At least 3 characters`); also unknown command |
| 3 | not found |
| 4 | conflict |
| 5 | business rule violated |

Pools and connections your app keeps open stop the process from exiting: close them in `console(onFinish: fn () => $pool->close())`.

## Errors, uniform

| Class | Console | MCP | HTTP |
|-------|---------|-----|------|
| `ValidationFailed` | exit 2 | `isError: true`, `{"error": {"kind": "validation", "fields": {...}}}` | 400 |
| `NotFound` | exit 3 | idem, `not_found` | 404 |
| `Conflict` | exit 4 | idem, `conflict` | 409 |
| `RuleViolated` | exit 5 | idem, `rule_violated` | 422 |
| anything else | exit 1 | idem, `internal`, generic message | 500 |

The error carries `message`, optional `fields` (per field), `code` (stable, machine-readable) and `data` (figures: **never put secrets in it**). A model reads the validation error of a tool call and can fix its arguments.

## Secrets

- On a **result** property, `#[Secret]` takes the value out of the result before any adapter sees it. It is written to a file created **before** the use case runs: `x` mode (never overwrites), 0600 from the first instant, removed if the use case fails. The adapters only report where it is (`secrets_file`).
- A use case that declares `result: X::class` with secrets **refuses to run** if no destination is known (console `--secrets-file F`, or a configured `SecretsDestination`): it fails before touching anything.
- On an **input** property, `#[Secret]` makes the console refuse it inline (it would end up in `ps` and in the shell history): `--password-file F` reads one line. Errors never echo it.
- php-mcp logs every JSON-RPC message with its arguments at DEBUG. The library wraps the logger with `info` as the minimum so tool inputs never land in the log.

## MCP over SSE: security

An MCP tool is remote code execution on your domain. So:

- **Authentication is mandatory and has no open default.** `McpHttpOptions` requires an `Authenticator`. `BearerTokenAuthenticator` compares `Authorization: Bearer <token>` with `hash_equals` against every configured token (no early exit), refuses to be built with no tokens or with tokens shorter than 16 characters, and `fromEnv()` throws if the variable is missing: a misconfigured server **does not start** instead of starting open. The token is read only from the header, never from the query string (access logs).
- Both endpoints are protected: `GET /mcp/sse` **and** `POST /mcp/message`. Otherwise a client id would be a bearer credential.
- Requests with an `Origin` header not in `allowedOrigins` get 403 (DNS rebinding; native MCP clients send none).
- **Restrict the tools**: `McpOptions(tools: [...])` is an allowlist. A tool that is not listed is not callable: it does not exist. Use cases can also opt out with `mcp: false`. Do not expose destructive use cases to the network you do not need to.
- `maxClients` bounds simultaneous SSE connections (503 beyond).
- Put TLS in front (reverse proxy / Cloudflare): the bearer token travels in a header. Behind a proxy set `publicBaseUrl` so the announced endpoint is right.
- stdio has no authentication on purpose: it is a child process of the client that launched it.
- Rotate tokens by configuring two (`new BearerTokenAuthenticator([$old, $new])`), then dropping the old one.

Other authentication (OIDC, per-client tokens)? Implement `Authenticator` (one method).

## How it works

php-mcp/server processes a message synchronously; a use case is a promise. Each incoming message runs in its own fiber (`react/async`): the dispatcher `await()`s the promise, the fiber suspends, the loop keeps serving everyone else. `UseCaseDispatcher` replaces php-mcp's dispatcher so that `tools/list` and `tools/call` come from the use case catalog (same validation as the console). It uses php-mcp's public constructors marked `@internal`, hence the `^3.3` pin.

## Development

```bash
nix develop            # PHP 8.2 + composer
nix run .#test         # phpunit (unit + end to end against the real server on a free port)
nix run .#analyse      # phpstan
```

## License

MIT
