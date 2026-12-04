# cohete/mcp

Declare a DDD use case **once**; get a **console command**, an **MCP tool** (stdio and Streamable HTTP, inside Cohete's own HTTP server) and, optionally, an **HTTP endpoint**. Async on ReactPHP, no code generation, no build. A use case can return a **promise** or an **RxPHP Observable**, and then every adapter streams what it emits.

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
$ claude mcp add --transport http bars https://app/mcp --header "Authorization: Bearer $TOKEN"   # or over Streamable HTTP, authenticated
```

> **Status.** Built for, and about to be used by, a SaaS app in production: its hand-written `bin/console` is the first thing this library replaces. Tested on PHP 8.2, 8.3, 8.4 and 8.5 (`nix flake check`).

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
composer require cohete/mcp     # needs cohete/framework ^0.2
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
// routes.json: MCP inside Cohete's HTTP server (same loop, same port)
{"method": "GET POST DELETE", "path": "/mcp", "handler": "Cohete\\Mcp\\Http\\McpStreamableHttpHandler"},   // Streamable HTTP: the current MCP transport
{"method": "GET",  "path": "/mcp/sse",         "handler": "Cohete\\Mcp\\Http\\McpSseHandler"},         // legacy SSE: only with McpHttpOptions(legacySse: true)
{"method": "POST", "path": "/mcp/message",     "handler": "Cohete\\Mcp\\Http\\McpMessageHandler"},
{"method": "POST", "path": "/usecases/{name}", "handler": "Cohete\\Mcp\\Http\\UseCaseEndpoint"}   // optional: only `http: true` use cases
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

## Returning Observables: streaming use cases

A use case may return a **promise** (one answer) or an **RxPHP `Observable`** (a stream of values over time). Nothing else changes: same attribute, same DTO, same errors, same adapters. Return an Observable and every adapter **streams** what it emits.

### What it is for

- **Progress of long tasks**: importing a catalog, processing a file, an AI agent working through steps. The client sees "42 of 100" instead of staring at a spinner for two minutes.
- **Results that arrive little by little**: a search that yields hits as it finds them, a log you follow live, a subscription to domain events.
- **Real-time feeds** that have no natural end: they run until the client is no longer interested.

### What you gain over a promise

- **The client sees progress.** Every value is delivered as it is emitted, not after the work is done.
- **Cancellation frees resources.** When the client gives up (Ctrl-C, a dropped connection, MCP `notifications/cancelled`) the library **unsubscribes** from your Observable, so the producer stops: no timers, queries or loops keep working for nobody. With a promise you can only wait.
- **Operators compose.** `map`, `filter`, `scan`, `bufferWithCount`, `throttle` (RxPHP's is a debounce: it emits the last value after a quiet period), `retry`, `timeout`, `concat`, `take`... the whole RxPHP vocabulary is available, in the use case, with no glue code.
- **No Redis, no queue, no worker.** It is the same process and the same event loop as the rest of your Cohete app: the stream is just values travelling down a connection that is already open.

### A complete example

```php
#[UseCase(name: 'bar:import', description: 'Imports bars one by one, reporting progress')]
final class ImportBars
{
    public function __construct(private readonly BarImporter $importer) {}

    public function __invoke(ImportBarsInput $in): Observable
    {
        return $this->importer->import($in->file)                       // Observable of one value per bar imported
            ->map(fn (int $done) => ['progress' => $done, 'total' => $in->total, 'message' => "Bar $done"])
            ->filter(fn (array $p) => $p['progress'] % 10 === 0)       // report every 10th bar, not every one
            ->timeout(60_000)                                           // give up if it stalls for a minute
            ->concat(Observable::of(['imported' => $in->total]));      // the LAST value is the result
    }
}
```

That is all. No change in how it is registered:

```
$ bin/console bar:import --file bars.csv --total 100            $ bin/console bar:import ... --json     # NDJSON
{"progress":1,"total":100,"message":"Bar 1"}                    {"progress":1,"total":100,"message":"Bar 1"}
...                                                             ...
{"imported":100}                                                {"imported":100}
```

### What each adapter does

The rule is the same everywhere: **every emitted value is delivered as it is emitted; the result of the call is the LAST value** (an Observable that completes without emitting gives an empty result). If you want a different result, shape it with operators: `->toArray()` for the whole list, `->scan(...)` for a running aggregate, `->concat(Observable::of($summary))` for a closing summary, as above.

| Adapter | Each emitted value | The result |
|---------|--------------------|------------|
| **Console** | one line (compact JSON for arrays; with `--json`, one JSON per line: **NDJSON**) | the last line. It is not printed twice |
| **MCP** (stdio, Streamable HTTP, legacy SSE) | a `notifications/progress` with the client's `progressToken`. The value goes as JSON in `message`; if it looks like `{"progress": 40, "total": 100, "message": "..."}` those numbers are used as they are, otherwise `progress` counts 1, 2, 3... | the final `tools/call` result: the last value as JSON text. So the last value is seen twice, as the last progress and as the result |
| **Streamable HTTP** | an SSE event in the **response of that same POST**, then the final response and the end of the stream. A call that sends a `progressToken` gets SSE as soon as the client accepts `text/event-stream` | the final JSON-RPC response, last event of the stream |
| **HTTP endpoint** (`POST /usecases/{name}`) | NDJSON line (`application/x-ndjson`), or SSE `event: item` if the client sends `Accept: text/event-stream` | the last item; SSE closes with `event: done` |

Details worth knowing:

- **MCP needs the `progressToken`.** A client that does not send `_meta.progressToken` in `tools/call` gets no progress, only the final result: the protocol has no other way to address the notifications. Claude Code and the official SDKs send it when they want progress. A client that only accepts `application/json` (Streamable HTTP) also gets only the result: JSON has no room for progress.
- **A promise-returning use case is untouched.** The HTTP endpoint decides when the first value arrives: no value, a normal JSON response; a first value, a stream.
- **`run()` still works** on a streaming use case: it waits for the end and returns the last value.

### Cancellation: nobody is looking, so stop working

| Where the client gives up | What happens |
|---------------------------|--------------|
| Console: Ctrl-C (SIGINT) or SIGTERM | Unsubscribes; stderr says `Error (cancelled)`; exit code **130** |
| MCP: `notifications/cancelled` with the `requestId` | Unsubscribes; the call answers with an error result of kind `cancelled` |
| Streamable HTTP: the POST connection drops | Unsubscribes |
| HTTP endpoint: the connection drops | Unsubscribes |
| MCP over legacy SSE: the client's stream closes | Everything that client had running is unsubscribed |
| MCP stdio: stdin closes | It is **not** cancelled: `echo '{...}' \| bin/mcp` waits for the answer. Only `notifications/cancelled` cancels |

"Unsubscribes" means `dispose()` on the subscription: RxPHP runs your producer's cleanup, so `Observable::interval()` cancels its timer, and your own `Observable::create(...)` gets its disposable called. **Write your producers so that disposing releases what they hold** (close the cursor, cancel the query, stop the timer). The library cannot stop code that does not honor the disposal. In an Observable built with `Observable::create`, return a `CallbackDisposable`.

An Observable you return must produce values on the ReactPHP loop. The library installs RxPHP's `EventLoopScheduler` on ReactPHP's loop if your app has not set a default scheduler.

### Errors in the middle of a stream

An error emitted by the Observable (`onError`, or an exception thrown inside `map`) goes through the same `errorMapper` as any other and ends the stream:

- Console: the values that already came are printed; the error goes to stderr with its exit code (2..5, or 1).
- MCP: the progress already sent stays sent; the call answers with an error result (`isError: true`, `{"error": {...}}`).
- HTTP endpoint: the status `200` was already sent with the first value, so the error is the **last line** (`{"error": {...}}` / `event: error`).

Use `retry` in the use case if a failure should not end the stream.

### Secrets and streams

`#[Secret]` applies to the **final value** only. Intermediate values are streamed **without** their secret properties (they are stripped, never delivered). When the Observable completes, the secrets of the last value are written to the 0600 file, as for a promise. If the stream fails or is cancelled the file is removed. If you do need a secret value mid-stream, the stream is the wrong place: give it to the client some other way.

### What it does not give you

- **It is not a persistent queue.** The stream lives in the process: if the process restarts, the work is gone and the client has to ask again. For work that must survive restarts or be retried later (payments, emails, imports you cannot lose), use a real queue (RabbitMQ, a table with a worker) and stream the *progress* of that job.
- **No replay or resume.** A client that reconnects starts from the beginning of a new run.
- **No back-pressure towards your producer.** A very fast producer and a slow client buffer in memory: reduce it at the source (`filter`, `bufferWithCount`, `throttle`).

## Errors, uniform

| Class | Console | MCP | HTTP |
|-------|---------|-----|------|
| `ValidationFailed` | exit 2 | `isError: true`, `{"error": {"kind": "validation", "fields": {...}}}` | 400 |
| `NotFound` | exit 3 | idem, `not_found` | 404 |
| `Conflict` | exit 4 | idem, `conflict` | 409 |
| `RuleViolated` | exit 5 | idem, `rule_violated` | 422 |
| anything else | exit 1 | idem, `internal`, generic message | 500 |
| client cancelled (streaming) | exit 130 | idem, `cancelled` | 499 |

The error carries `message`, optional `fields` (per field), `code` (stable, machine-readable) and `data` (figures: **never put secrets in it**). A model reads the validation error of a tool call and can fix its arguments.

## Secrets

- On a **result** property, `#[Secret]` takes the value out of the result before any adapter sees it. It is written to a file created **before** the use case runs: `x` mode (never overwrites), 0600 from the first instant, removed if the use case fails. The adapters only report where it is (`secrets_file`).
- A use case that declares `result: X::class` with secrets **refuses to run** if no destination is known (console `--secrets-file F`, or a configured `SecretsDestination`): it fails before touching anything.
- On an **input** property, `#[Secret]` makes the console refuse it inline (it would end up in `ps` and in the shell history): `--password-file F` reads one line. Errors never echo it.
- php-mcp logs every JSON-RPC message with its arguments at DEBUG. The library wraps the logger with `info` as the minimum so tool inputs never land in the log.

## MCP over HTTP: security

An MCP tool is remote code execution on your domain. The same rules apply to the Streamable HTTP endpoint (`/mcp`), to the legacy SSE endpoints and to the HTTP use case endpoint:

- **Authentication is mandatory and has no open default.** `McpHttpOptions` requires an `Authenticator`. `BearerTokenAuthenticator` compares `Authorization: Bearer <token>` with `hash_equals` against every configured token (no early exit), refuses to be built with no tokens or with tokens shorter than 16 characters, and `fromEnv()` throws if the variable is missing: a misconfigured server **does not start** instead of starting open. The token is read only from the header, never from the query string (access logs).
- Every method of every endpoint is protected: `GET`, `POST` and `DELETE` on `/mcp`, and (legacy) `GET /mcp/sse` **and** `POST /mcp/message`. Otherwise a session or client id would be a bearer credential. Session ids are 128 random bits.
- Requests with an `Origin` header not in `allowedOrigins` get 403 (DNS rebinding; native MCP clients send none).
- **Restrict the tools**: `McpOptions(tools: [...])` is an allowlist. A tool that is not listed is not callable: it does not exist. Use cases can also opt out with `mcp: false`. Do not expose destructive use cases to the network you do not need to.
- `maxClients` bounds simultaneous Streamable HTTP sessions or legacy SSE connections (503 beyond). Idle sessions expire after an hour.
- Put TLS in front (reverse proxy / Cloudflare): the bearer token travels in a header. Behind a proxy set `publicBaseUrl` so the announced endpoint is right.
- stdio has no authentication on purpose: it is a child process of the client that launched it.
- Rotate tokens by configuring two (`new BearerTokenAuthenticator([$old, $new])`), then dropping the old one.

## Which transport

| Transport | Route | Use |
|-----------|-------|-----|
| stdio | `bin/mcp-stdio` | Claude Code on the same machine |
| **Streamable HTTP** | `GET POST DELETE /mcp` | Remote clients: **the current MCP spec**. One endpoint, `Mcp-Session-Id` header, answers as JSON or as an SSE stream according to `Accept`; `GET` opens a standalone server-to-client stream; `DELETE` ends the session |
| Legacy SSE | `GET /mcp/sse` + `POST /mcp/message` | Old clients. **Off by default**: enable with `McpHttpOptions(legacySse: true)`; otherwise the routes answer 404 |

Other authentication (OIDC, per-client tokens)? Implement `Authenticator` (one method).

## How it works

php-mcp/server processes a message synchronously; a use case is a promise or an Observable. Each incoming message runs in its own fiber (`react/async`): the dispatcher `await()`s the promise, the fiber suspends, the loop keeps serving everyone else. `UseCaseDispatcher` replaces php-mcp's dispatcher so that `tools/list` and `tools/call` come from the use case catalog (same validation as the console). It uses php-mcp's public constructors marked `@internal`, hence the `^3.3` pin.

## Development

```bash
nix develop            # newest PHP of the matrix (8.5) + composer; `nix develop .#php83` for another
nix run .#test         # phpunit (unit + end to end against the real server on a free port); `.#test-php83`...
nix run .#analyse      # phpstan
nix flake check        # the matrix: one check per PHP version, 8.2, 8.3, 8.4 and 8.5
```

After changing `composer.lock`, the vendor hash in `flake.nix` must be refreshed (`vendorHash`; set `lib.fakeHash`, run `nix flake check`, paste the hash it prints).

## License

MIT
