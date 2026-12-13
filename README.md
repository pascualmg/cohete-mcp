# cohete/mcp

Write a normal PHP use case. Get a console command, an MCP tool for AI agents, an HTTP endpoint and a web form, with nothing else to write.

## The magic

```php
#[UseCase(name: 'bar:register', description: 'Registers a bar', result: BarRegistered::class, group: 'Bars', mcp: true, http: true)]
final class RegisterBar
{
    public function __invoke(RegisterBarInput $in): PromiseInterface   // a promise, or an RxPHP Observable to stream
    {
        // your domain code
    }
}

final readonly class RegisterBarInput                                   // the one description of the input
{
    public function __construct(
        #[Field(description: 'URL slug, unique', minLength: 3, maxLength: 40, pattern: '^[a-z0-9-]+$')] public string $slug,
        public string $name,
        public Plan $plan = Plan::Free,                                 // backed enum -> a choice everywhere
    ) {}
}
```

That is all (the full, runnable version is in [`examples/`](examples)). Four things come out for free, from that one class:

| Channel | What you get | How you use it |
|---------|--------------|----------------|
| **Console** | a command with `--help`, typed options, `--json`, exit codes | `bin/console bar:register --slug my-bar --name "My Bar" --plan pro` |
| **MCP tool** | name, description, input and output JSON Schema, for Claude and other agents (stdio and Streamable HTTP) | `claude mcp add bars -- php bin/mcp-stdio` |
| **HTTP endpoint** | `POST /commands/bar:register`, and the catalog `GET /commands` that lists what the caller may run | `curl -H "Authorization: Bearer $TOKEN" -d '{"slug":"my-bar","name":"My Bar"}' https://app/commands/bar:register` |
| **Web form** | one form per command, built from the catalog, no hand-written screen | `<cohete-commands catalog="/commands" run="/commands"></cohete-commands>` |

Validation, roles, confirmation of destructive commands, errors and secrets behave the same in the four, because they all go through the same runner. Async on ReactPHP, no code generation, no build.

> **Status.** Built for, and about to be used by, a SaaS app in production: its hand-written `bin/console` is the first thing this library replaces. Tested on PHP 8.2, 8.3, 8.4 and 8.5 (`nix flake check`).

## How it fits together

One use case, four doors, one runner:

```mermaid
flowchart TD
    UC["Use case<br/>UseCase attribute + input DTO + result class"]
    UC --> CON["Console<br/>bin/console"]
    UC --> MCP["MCP tool<br/>stdio / Streamable HTTP"]
    UC --> HTTP["HTTP endpoint<br/>GET /commands, POST /commands/name"]
    HTTP --> WC["Web component<br/>&lt;cohete-commands&gt;"]
    CON --> R
    MCP --> R
    HTTP --> R
    subgraph R["UseCaseRunner: the same for every channel"]
        direction TB
        A["1. roles: may this Principal run it?"] --> B["2. validate input (and confirm if destructive)"]
        B --> C["3. reserve the secrets file"]
        C --> D["4. call your handler with Invocation: Principal, Channel, requestId"]
        D --> E["5. secrets out of the result, errors to UseCaseError"]
    end
    R --> H["OnInvoke hook<br/>one audit line per call, input sanitized"]
```

What a call looks like from the web form, `<cohete-commands>` (the HTTP status of a validation error is 400):

```mermaid
sequenceDiagram
    actor U as Person
    participant W as cohete-commands
    participant S as Cohete server
    participant R as UseCaseRunner
    participant H as Your use case
    W->>S: GET /commands (the Authenticator says who asks)
    S-->>W: catalog: only what this Principal may run, with input and output schema
    W-->>U: one form per command
    U->>W: fills the form and sends
    W->>S: runCommand: POST /commands/bar:register (JSON)
    S->>R: run(name, input, Principal)
    alt invalid input
        R-->>S: ValidationFailed (fields)
        S-->>W: HTTP 400 {error: {kind: validation, fields}}
        W-->>U: message on top, each error next to its field
    else valid
        R->>H: __invoke(input, Invocation)
        H-->>R: promise (or Observable)
        R-->>S: result, secrets taken out
        S-->>W: 200 JSON (a streaming use case: NDJSON, or SSE with Accept: text/event-stream)
        W-->>U: result drawn from the output schema
    end
```

A use case that returns an Observable streams to the console, to MCP (progress notifications) and to `POST /commands/{name}`. The `<cohete-commands>` component does not read streams yet: it tells you to use the console for those.

Secrets never travel in the answer:

```mermaid
flowchart LR
    S1["Result property marked Secret"] --> RN["UseCaseRunner"]
    RN -->|"the value"| F["file created BEFORE the run<br/>mode x, 0600, removed if it fails"]
    RN -->|"the rest + secrets_file: path"| O["console output, MCP response, HTTP response"]
    RN -.->|"never"| L["logs and OnInvoke hook"]
```

## What it solves

Every app ends up with a hand-written `bin/console` (option parsing, `--json`, error formatting, secrets to a file) and, now, an MCP server that repeats the same input description for a model. This library derives all of it from the use case:

| From | You get |
|------|---------|
| the input DTO (types, `?T`, defaults, enums, `#[Field]`) | the JSON Schema of the MCP tool, the console options and `--help`, and the validation (errors per field) |
| `#[UseCase]` on the invokable handler | the console command name and, if it says so (`mcp: true`, `http: true`), the MCP tool and the HTTP endpoint |
| the `result` class (types, `#[Field(format: ...)]`) | the output schema: MCP `outputSchema` and `structuredContent` |
| `destructive: true, confirm: 'slug'` | a confirmation the server demands in every channel, and the MCP `destructiveHint` / `idempotentHint` |
| the `Authenticator` (or the app, for the console and stdio) | a `Principal`, which the handler receives in an `Invocation` with the channel and a request id |
| `#[Secret]` on a result property | the value never reaches stdout, the MCP response, the HTTP response or the logs: it goes to a 0600 file |
| `UseCaseError` (`ValidationFailed`, `NotFound`, `Conflict`, `RuleViolated`) | the same error in every channel: exit code, MCP `isError` result, HTTP status |
| `roles: [...]` | who may see it and run it, in every channel: the catalog, `tools/list` and the runner |
| an `OnInvoke` hook | one call per invocation (ok, rejected, failed, cancelled) with the input sanitized: an audit line |

## Installation (5 minutes)

```bash
composer require cohete/mcp     # needs cohete/framework ^0.2; pins php-mcp/server ~3.3.0 and php-mcp/schema ~1.0.2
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
        mcp: new McpOptions(serverName: 'my-app', tools: ['bar_find']),                          // allowlist on top of `mcp: true`; null = all `mcp: true`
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
{"method": "GET",  "path": "/commands",        "handler": "Cohete\\Mcp\\Http\\CatalogEndpoint"},  // optional: what THIS principal may run over HTTP
{"method": "POST", "path": "/commands/{name}", "handler": "Cohete\\Mcp\\Http\\UseCaseEndpoint"}   // optional: runs one (`http: true`, allowed by its roles)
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

## Exposing is opt-in

A use case is a console command and nothing else unless its attribute says otherwise: `mcp` and `http` are `false` by default. Putting a use case on the network is a decision written next to it, never a side effect of registering it.

```php
#[UseCase(name: 'bar:find', readOnly: true, mcp: true)]               // console + MCP tool
#[UseCase(name: 'bar:import', mcp: true, http: true)]                 // console + MCP + GET /commands + POST /commands/bar:import
#[UseCase(name: 'data:forget', destructive: true)]                    // console only (over SSH)
```

`McpOptions(tools: [...])` still narrows what MCP lists, on top of that: a tool must say `mcp: true` **and** be in the allowlist.

`group: 'Bars'` names the section a UI shows the use case under (a dashboard). It changes nothing else.

## Who calls: Principal and Invocation

An `Authenticator` answers **who** makes an HTTP request: a `Principal` (`id`, `name`, `roles`), or `null` to refuse it (401). The handler gets it, if it asks, in an `Invocation`: its OPTIONAL last argument (the only one, for a use case without input).

```php
#[UseCase(name: 'bar:unpublish', destructive: true, confirm: 'slug', mcp: true)]
final class UnpublishBar
{
    public function __invoke(UnpublishBarInput $in, Invocation $invocation): PromiseInterface
    {
        // $invocation->principal  ?Principal: who (null = nobody identified)
        // $invocation->channel    Channel::Console | Channel::Mcp | Channel::Http
        // $invocation->requestId  unique per call, for the logs
    }
}
```

| Channel | Where the Principal comes from |
|---------|--------------------------------|
| HTTP endpoint | the `Authenticator` of `McpHttpOptions`, on every request |
| MCP Streamable HTTP / legacy SSE | the `Authenticator`, when the session is opened. **The session belongs to that principal**: another principal's requests with its `Mcp-Session-Id` get 404. Principals are compared by id and name, so two tokens without a Principal (both "bearer", no id) count as the SAME one and can use each other's sessions: to really bind a session, give each token a Principal with its own id |
| Console | the app: `$useCases->console(principal: $operator)`. The library does not parse identities from the command line: the app reads its own global option (and removes it from `$argv`) or the system user. `null` = nobody identified. When finding out takes I/O, pass a **Closure** (see below) |
| MCP stdio | the app: `$useCases->serveStdio($principal)`. stdio has no authentication (it is a child process of its client) |

**A principal that needs a query.** If knowing who runs the console means asking the database (an operator by email), give a Closure that returns the Principal or a **promise** of it. `run()` calls it only when a command really runs (`--help` does not), **inside its own `Loop::run()`** and in a fiber (it may `await`). If it throws or rejects, nothing runs (a `UseCaseError` keeps its exit code). Ctrl-C while it resolves exits 130 and nothing runs.

```php
$email = $app->takeGlobalOption($argv, '--operator');                    // the app's own option, removed from $argv
$useCases->console(principal: fn () => $operators->byEmail($email)       // PromiseInterface<?Principal>
    ->then(fn (?Operator $o) => $o === null ? null : new Principal($o->id, $o->name, ['platform'])))->run($argv);
```

Do **not** `await` it yourself before `run()`: that runs the loop once to wait and the library runs it again, and connection pools that live across both runs (react/mysql's) break ("malformed packet").

`BearerTokenAuthenticator` maps each token to a Principal: `new BearerTokenAuthenticator([$adaToken => new Principal('op-1', 'Ada', ['platform'])])`. A token given without one (a string, a list, `fromEnv()`) is a principal without id named `bearer`: allowed, not identified. The same token twice refuses to build (`Duplicate bearer token`): one token, one principal. Any other scheme (a session cookie, OIDC) is a class with one method, `authenticate(ServerRequestInterface)`, that returns a `?Principal` **or a promise of one** (a session looked up in a database). See "Session cookie" below.

## Who may see it: roles

`roles: ['platform']` on `#[UseCase]` limits a use case to principals with **at least one** of those roles. Without `roles`, anyone the channel lets in. It applies in **every** channel, and the **runner** checks it, so no adapter can skip it:

| Where | A principal without the role |
|-------|------------------------------|
| `GET /commands` | does not see it |
| MCP `tools/list` | does not see it (the list is per session: per principal) |
| `POST /commands/{name}` | 404 `unknown_use_case`, byte for byte the answer for a name that does not exist |
| MCP `tools/call` | `Unknown tool`, the same JSON-RPC error as a tool that does not exist |
| Console | `Error (not_found): Unknown use case` (exit 3) |

The check comes before reading the input: an invalid input does not reveal that the use case exists. A `null` principal has no roles, so the console (or stdio) has to be given a Principal with the roles to run such a use case: `console(principal: new Principal(null, 'platform', ['platform']))`. Fail closed.

## The catalog for a UI: `GET /commands`

A dashboard does not need hand-written screens: it reads what it may run and builds menus, forms and result views from it. `CatalogEndpoint` (route `GET /commands`) answers, for the principal that asks, every use case that is `http: true` **and** allowed by its `roles`:

```jsonc
{"commands": [
  {"name": "bar:unpublish", "description": "Takes a bar's web offline", "group": "Bars",
   "readOnly": false, "destructive": true, "idempotent": true,
   "confirm": {"field": "slug", "hint": "Destructive: type the value of `slug` again to confirm"},  // null if not destructive;
                                                                                                    // {"field": null, "value": "<name>", ...} to type the name
   "input":  {"type": "object", "properties": {...}, "required": ["slug", "confirm"]},             // what POST /commands/{name} takes
   "output": {"type": "object", "properties": {"url": {"type": "string", "format": "uri"}, ...}}}  // null without a result class
]}
```

- Not listed means not runnable: `POST /commands/{name}` (`UseCaseEndpoint`, the same as before) refuses what the catalog does not show, with the same 404 as a name that does not exist.
- A use case that is not `http: true` (console only, or MCP only) is never in it.
- Sorted by name. `Cache-Control: no-store` and `Vary: Authorization, Cookie`: it depends on who asks.
- Running one is `POST /commands/{name}` with the input as a JSON object; a streaming use case answers NDJSON (or SSE with `Accept: text/event-stream`), as described under streaming.

The paths are yours: the handlers read only the `{name}` route parameter. Mount them where your app wants (`/comandos`, `/admin/commands`...).

## Dashboard: `<cohete-commands>`

The library ships a web component that **is** that dashboard: one form per command, built from the catalog. An ES module without build or dependencies, in `assets/cohete-commands.js`. The library does not serve it; your app does, from where the package has it:

```php
use Cohete\Mcp\Http\CommandsUi;

$js = file_get_contents(CommandsUi::path());   // read it at boot: if it is missing, do not start
// serve it at e.g. GET /panel/cohete-commands.js, Content-Type: text/javascript, with an ETag and `no-cache`
```

```html
<cohete-commands catalog="/commands" run="/commands" lang="es" currency="EUR"></cohete-commands>
<script type="module">
  const panel = document.querySelector('cohete-commands');
  panel.fetcher = (url, init = {}) => {                 // EVERY request goes through it: add your CSRF header here
    const headers = new Headers(init.headers);
    headers.set('X-CSRF-Token', csrfOfThisSession);
    return fetch(url, { ...init, headers });
  };
  panel.addEventListener('cohete-commands:unauthorized', () => location.assign('/login'));
  await import('/panel/cohete-commands.js');            // define it AFTER setting the fetcher
</script>
```

| | |
|---|---|
| `catalog` | URL of `GET /commands` |
| `run` | base of `POST {run}/{name}` |
| `lang` | `en` or `es` (or the closest `lang` of the page); `texts` (property) overrides any text |
| `currency` | for `cents` in results (default `EUR`) |
| `fetcher` (property) | the `fetch` used for every request (default `fetch`). Set it before the element is defined; set later, the catalog is asked again through it |
| `cohete-commands:unauthorized` | event on a 401 (catalog or run): the app decides (its login) |
| `cohete-commands:result` | event after every run, `detail: {name, response}` |

```js
import { runCommand } from '/panel/cohete-commands.js';
const r = await runCommand('/commands', 'bar:find', { slug: 'demo' }, { fetcher });
// {ok: true, status, result} | {ok: false, status, error: {kind, code?, message, fields?}}; never throws (status 0: network)
```

`runCommand` is what the component uses: your own screens (a list with a button per row) import it, so the CSRF header, the Origin and the errors live in one place.

What it draws:

- Commands grouped by `group`, each group a `<details>` (the first open), each command a `<details>` with its name and description.
- The form from `input`: `string` is a text input (`email`, `url` by `format`), `date` and `date-time` native inputs, `integer` a number with `step=1`, **`cents` a text input that takes `12,50` and sends `1250`**, `boolean` a checkbox, an `enum` a `<select>`, `required` is `required` with an asterisk, the `description` is help text tied with `aria-describedby`. A nested object or list is a JSON `<textarea>` (it works; it is not pretty).
- **One submit at a time**: the button is disabled and says "Running…" until the answer. `readOnly` commands say "Query".
- **Destructive**: a red button, "Run (cannot be undone)", and one more field to type the confirmation; the button stays disabled until it has something, and its value travels as `confirm`. The **server** decides (the runner has checked it since 0.2); the browser only avoids the careless tap.
- The result, from `output`, in an `aria-live` region: an object as a `<dl>` with its `message` (or `mensaje`) on top; `format: uri` as `<a target="_blank" rel="noopener noreferrer">Open</a>`, never a popup; `date-time` with `Intl.DateTimeFormat`; `cents` as money; a list of objects as a table that scrolls by itself. Without `output`, the JSON.
- Errors: the `message` on top (`role="alert"`) and each of `fields` next to its field (`aria-invalid`). A 404 says "That command does not exist or you cannot use it", without telling which, like the server.
- At 390 px: one column, inputs at 100 %, 44 px buttons. No Shadow DOM, so you can theme it: `cc-*` classes in the light DOM and one small stylesheet injected once (`#cohete-commands-style`).

What it does **not** do:

- **Security is the server's**: it is a convenience over `POST /commands/{name}`. Everything that comes from the server is written with `textContent` or `setAttribute`, never as HTML, and only `http:`/`https:` values become links (a `javascript:` value is shown as text).
- No CSRF, no cookies, no login: that is the `fetcher` and the event.
- **No streaming** in v1: a command that answers NDJSON/SSE is not read (the connection is dropped, so the server cancels it), and it says "This command answers as a stream: use it from the console". The catalog does not say which ones stream.
- No routing: one element, one page.

Try it: `examples/serve.php` serves `GET /ui` (the page, `?lang=es`), `GET /ui/cohete-commands.js` (from `CommandsUi::path()`) and `GET /ui/login` (a stand-in login for the example session):

```bash
EXAMPLE_MCP_TOKEN=$(openssl rand -hex 32) EXAMPLE_OPERATOR_SESSION=s1:csrf1 EXAMPLE_PANEL_ORIGIN=http://127.0.0.1:8080 \
  PORT=8080 php examples/serve.php      # then open http://127.0.0.1:8080/ui/login
```

## Shutting down: `close()`

`McpStreamableHttpHandler::close()` closes its transport: every MCP session ends, and the session gc timer of php-mcp (a periodic timer that `bind()` starts) stops, so the event loop can end. Call it when the server stops (`SIGTERM`, next to closing your pools) and in the tearDown of tests that build the container; idempotent. `StreamableHttpTransport::close()` does the same if you hold the transport.

## Audit: the `OnInvoke` hook

```php
final class AuditLine implements OnInvoke
{
    public function __invoke(Definition $definition, ?Principal $principal, Channel $channel, InvocationResult $result): void
    {
        $this->log->info('command', ['name' => $definition->name, 'who' => $principal?->id, 'channel' => $channel->value,
            'status' => $result->status->value, 'error' => $result->error['code'] ?? null, 'input' => $result->input]);
    }
}

UseCaseModule::definitions(handlers: [...], onInvoke: AuditLine::class /* from the container, or an instance */);
```

- It is called **once per invocation, in every channel**, when it ends: `ok`; `rejected` (before the handler ran: invalid input, missing confirmation, a principal without the role, no secrets destination); `failed` (the handler ran and failed); `cancelled` (a streaming client gave up).
- `$result->input` is **sanitized**: only the declared fields that are neither `#[Secret]` nor `#[Field(sensitive: true)]`, nested DTOs filtered the same way; unknown keys are dropped (a mistyped `pasword` would carry the password all the same); never the `confirm`.
- `$result->error` is the error as the client saw it (`kind`, `message`, `code`, `fields`, `data`), not the exception: a trace can carry the raw input.
- It does not get the result data, and it is **not a source of truth**: it runs after the fact, outside the use case's transaction. What a use case decided belongs in its own events.
- Keep it quick (it runs on the loop). If it throws, the call is not affected; the failure is logged.
- Not audited: a name that does not exist, or a use case that is not exposed on that channel at all (not `http`, not `mcp`, not in the MCP allowlist).

`#[Field(sensitive: true)]` marks personal data (an email, a phone): the console still takes it inline (unlike `#[Secret]`), but validation errors do not echo it (not even its type) and the hook never sees it.

## Session cookie, and several authenticators

The library does not know your cookie, your sessions or your login: an `Authenticator` gets the request and returns a `Principal`, `null`, or a **promise** of one. [`examples/src/SessionCookieAuthenticator.php`](examples/src/SessionCookieAuthenticator.php) is a complete example to copy. Whatever you write, because a browser sends the cookie on its own:

- read only your cookie (`__Host-` prefix in production);
- for anything that writes (`POST`), demand the **exact `Origin`** of your dashboard **and** a CSRF token tied to the session in a header (`X-CSRF-Token`);
- set `McpHttpOptions(allowedOrigins: ['https://your-panel'])`: any other `Origin` gets 403 before your authenticator runs;
- return `null` for what is not yours: never throw (a rejected promise is a 401 too).

`FirstOfAuthenticator` combines several: the first that recognizes the request wins. A Bearer per operator for MCP clients and the operator's session for the dashboard, both giving the same Principal:

```php
new McpHttpOptions(
    authenticator: new FirstOfAuthenticator(
        new BearerTokenAuthenticator([$adaToken => $ada, $graceToken => $grace]),   // MCP
        new MySessionCookieAuthenticator($sessions, 'https://panel.example'),        // dashboard
    ),
    allowedOrigins: ['https://panel.example'],
);
```

Synchronous authenticators stay synchronous; the first that answers with a promise makes the answer a promise. Every endpoint of the library (`/mcp`, `/commands`, `/commands/{name}`, the legacy SSE ones) accepts either.

## Destructive use cases: confirm

`destructive: true` marks a use case that destroys or undoes something (takes a web offline, cuts a service, regenerates tokens). It runs only if the input carries `confirm` equal to the value of the field named by `confirm:`, or, without it, to the use case name. The **runner** checks it, so every channel demands it:

| Channel | How to confirm |
|---------|----------------|
| Console | `bin/console bar:unpublish --slug demo --confirm demo` (`--help` says what to type) |
| MCP | the argument `confirm`, required in the tool's `inputSchema`, with a description that says what to type |
| HTTP | `{"slug": "demo", "confirm": "demo"}` |

Missing or different: `ValidationFailed` (exit 2, `isError`, 400) with the field `confirm` and the code `confirmation_required` or `confirmation_mismatch`. Nothing runs. Typing the value again is a speed bump for humans and models, not an authorization: who may call it at all is the Authenticator's and the allowlist's business.

Rules checked when the use case is registered (the app does not start otherwise): `confirm:` only with `destructive: true`; it names a required, non-secret string or integer field; `readOnly` and `destructive` exclude each other; the input of a destructive use case cannot have its own field `confirm`.

MCP annotations: `readOnlyHint` always; for a use case that writes, `destructiveHint` (from `destructive`) and `idempotentHint` (from `idempotent: true`: calling it twice with the same input does nothing more).

## Output schema

The `result` class gives the output schema, with the same engine as the input: types, `?T`, enums, `DateTimeInterface` (`date-time`), nested DTOs and lists (`#[Field(items: ...)]`), descriptions. `#[Secret]` properties are not in it (they never leave); `secrets_file` is, when there are secrets. Every property is required: an output always carries all of them. `#[Field(format: ...)]` adds the JSON Schema `format`, in the output and in the input:

```php
final readonly class BarUnpublished
{
    public function __construct(
        public string $slug,
        #[Field(format: Format::URI)] public string $url,     // a link a UI can open
        public DateTimeImmutable $unpublishedAt,              // date-time by itself
        #[Field(format: Format::CENTS)] public int $refund,   // money in minor units: 1250 is 12.50
    ) {}
}
```

`Format` has `URI`, `EMAIL`, `DATE`, `DATE_TIME` and `CENTS`. Over MCP the schema is the tool's `outputSchema`, and a successful call carries the result as `structuredContent` too (MCP 2025-06-18), besides the same JSON as text for older clients. A streaming use case (Observable) with a `result` class: the schema and the `structuredContent` describe the FINAL value (the last one emitted), not the progress values. A result class serialized by its own hand (`JsonSerializable`, `Stringable`) has no output schema: its properties say nothing about its shape. A list of rows is a property: `#[Field(items: Row::class)] public array $rows`.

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
| **HTTP endpoint** (`POST /commands/{name}`) | NDJSON line (`application/x-ndjson`), or SSE `event: item` if the client sends `Accept: text/event-stream` | the last item; SSE closes with `event: done` |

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
- **Restrict the tools**: `McpOptions(tools: [...])` is an allowlist. A tool that is not listed is not callable: it does not exist. On top of it, a use case is only an MCP tool if it says `mcp: true` (opt-in). Do not expose destructive use cases to the network you do not need to; those you do, confirm (`destructive: true`).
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

Other authentication (OIDC, a session cookie)? Implement `Authenticator` (one method, returns `?Principal` or a promise of it), and combine several with `FirstOfAuthenticator`.

## How it works

php-mcp/server processes a message synchronously; a use case is a promise or an Observable. Each incoming message runs in its own fiber (`react/async`): the dispatcher `await()`s the promise, the fiber suspends, the loop keeps serving everyone else. `UseCaseDispatcher` replaces php-mcp's dispatcher so that `tools/list` and `tools/call` come from the use case catalog (same validation as the console). It uses php-mcp's public constructors marked `@internal`, and subclasses php-mcp/schema's `Tool` and `CallToolResult` to add `outputSchema` and `structuredContent`, which they do not model yet: hence the `~3.3.0` and `~1.0.2` pins (patch releases only). `UpstreamCanaryTest` goes red the day upstream models them, and says which subclass to delete.

## Upgrading from 0.3

0.4 only adds: the `<cohete-commands>` component (`assets/cohete-commands.js`, `CommandsUi::path()`) and `close()` on `McpStreamableHttpHandler` (and an idempotent `StreamableHttpTransport::close()` that stops the gc timer). Nothing to change. If your tests stopped php-mcp's gc timer by reflection, call `close()` instead.

## Upgrading from 0.2

0.3 adds the dashboard side (`GET /commands`, roles, the `OnInvoke` hook, async and cookie authentication, a Closure principal for the console). For an app that uses none of it, **one** thing changes:

1. **The 404 of `POST /commands/{name}` (`UseCaseEndpoint`) for an unknown use case** is now the uniform error `{"error": {"kind": "not_found", "message": "Unknown use case 'x'", "code": "unknown_use_case"}}`; it was `{"error": "Unknown use case"}`. Same status. Only a client that parsed that body is affected.

Source compatible, but worth knowing:

- `Authenticator::authenticate()` is declared `Principal|PromiseInterface|null`. Your implementations returning `?Principal` keep working as they are. Code that calls an Authenticator itself must now expect a promise from an asynchronous one. `Guard::authenticate()` throws for those; the library's handlers use the new `Guard::withPrincipal()`.
- The example mounts `/commands` and `/commands/{name}`; `/usecases/{name}` still works there (the path was always the app's).
- `UseCaseRunner` and `UseCases` take an optional `onInvoke`; `console(principal:)` also accepts a Closure.

## Upgrading from 0.1

0.2 breaks compatibility in three places:

1. **`mcp` is `false` by default** (it was `true`). Add `mcp: true` to every use case that must stay an MCP tool; a forgotten one disappears from `tools/list` (fail closed). `http` was and is `false`.
2. **`Authenticator::authenticate()` returns `?Principal`** (it returned `bool`). `BearerTokenAuthenticator` keeps its constructor; your own authenticators return a `Principal` instead of `true` and `null` instead of `false`. `Guard::check()` is now `Guard::authenticate()`, which returns the refusal or the Principal.
3. `SseTransport::registerClient()` takes the Principal; `__invoke` may take a second argument (`Invocation`), and a use case with no input may take only that.

## Development

```bash
nix develop            # newest PHP of the matrix (8.5) + composer; `nix develop .#php83` for another
nix run .#test         # phpunit (unit + end to end against the real server on a free port); `.#test-php83`...
nix run .#analyse      # phpstan
nix flake check        # the matrix: one check per PHP version, 8.2, 8.3, 8.4 and 8.5
make ui-test           # inside `nix develop`: the browser tests of <cohete-commands> (tests/Browser, Playwright + Chromium
                       # from the store; they start examples/serve.php themselves). NOT in `nix flake check` (no Chromium there)
```

After changing `composer.lock`, the vendor hash in `flake.nix` must be refreshed (`vendorHash`; set `lib.fakeHash`, run `nix flake check`, paste the hash it prints).

## License

MIT
