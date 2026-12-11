# Changelog

## 0.2.0 (unreleased)

**BREAKING**: see "Upgrading from 0.1" in the README.

- **BREAKING. Exposing is opt-in**: `#[UseCase]` has `mcp: false` by default (it was `true`); `http` stays `false`. A use case is only an MCP tool or an HTTP endpoint if its attribute says so. `McpOptions(tools: [...])` narrows that further.
- **BREAKING. Who calls**: `Authenticator::authenticate()` returns `?Principal` (`id`, `name`, `roles`) instead of `bool`. `BearerTokenAuthenticator` maps each token to a Principal (`[$token => new Principal(...)]`); a token without one is a principal without id. `Guard::check()` becomes `Guard::authenticate()`.
- The handler may take an `Invocation` (principal, channel `console`/`mcp`/`http`, unique request id) as its optional last argument. Console: `console(principal: ...)`, resolved by the app. MCP stdio: `serveStdio($principal)`. MCP over HTTP: the principal that opened the session; a session used with another principal's token answers 404.
- `destructive: true` with `confirm: '<field>'`: the runner demands `confirm` equal to that field (or to the use case name, without `confirm:`) in every channel (`--confirm` in the console, the `confirm` argument in MCP, the body in HTTP); otherwise `ValidationFailed` (`confirmation_required` / `confirmation_mismatch`) and nothing runs. Incoherent declarations fail at registration.
- MCP annotations: `destructiveHint` and `idempotentHint` (new `idempotent: true`) for use cases that write; `readOnlyHint` as before.
- `group: '...'`: the section a UI shows the use case under (`Definition::$group`).
- Output schema from the `result` class (`Definition::$outputSchema`, same engine as the input; `#[Secret]` left out, `secrets_file` in). Published as the MCP `outputSchema`; a successful call also carries `structuredContent`.
- `#[Field(format: ...)]` and `Schema\Format` (`uri`, `email`, `date`, `date-time`, `cents`), in input and output schemas.
- `php-mcp/server` pinned to `~3.3.0` (was `^3.3`) and `php-mcp/schema` required directly at `~1.0.2`: the library uses php-mcp's `@internal` constructors and subclasses `Tool` and `CallToolResult`. `UpstreamCanaryTest` fails when upstream models `outputSchema` / `structuredContent`, naming the subclass to delete.
- `BearerTokenAuthenticator` refuses the same token twice (`Duplicate bearer token`): one token, one principal.
- An MCP session is bound to its principal by id and name: two tokens without a Principal count as the same one. Give each token a Principal with an id to bind sessions for real.
- Example: `bar:unpublish` (destructive, confirmed by slug, with Invocation and output schema); the example token identifies a principal.

## 0.1.0 (`015bdcf`, never tagged)

- First version: `#[UseCase]`, `#[Field]`, `#[Secret]`; JSON Schema generated from the DTO; console, MCP stdio, MCP Streamable HTTP and legacy SSE (authenticated, inside Cohete's HTTP server) and an optional HTTP endpoint; uniform domain errors; secrets to 0600 files.
- MCP Streamable HTTP transport (single `/mcp` endpoint, `Mcp-Session-Id`, JSON or SSE answers, DELETE). Legacy SSE is off by default (`legacySse`).
- Streaming use cases: a use case may return an RxPHP `Observable`. Values are streamed by every adapter (console lines / NDJSON, MCP progress notifications, SSE events, HTTP NDJSON/SSE); cancelling unsubscribes. The package was renamed from `cohete/usecase` to `cohete/mcp`.
- PHP 8.2, 8.3, 8.4 and 8.5 tested in a Nix matrix (`nix flake check`); CI workflow.
