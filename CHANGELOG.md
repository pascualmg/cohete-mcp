# Changelog

## Unreleased

- First version: `#[UseCase]`, `#[Field]`, `#[Secret]`; JSON Schema generated from the DTO; console, MCP stdio, MCP Streamable HTTP and legacy SSE (authenticated, inside Cohete's HTTP server) and an optional HTTP endpoint; uniform domain errors; secrets to 0600 files.
- MCP Streamable HTTP transport (single `/mcp` endpoint, `Mcp-Session-Id`, JSON or SSE answers, DELETE). Legacy SSE is off by default (`legacySse`).
- Streaming use cases: a use case may return an RxPHP `Observable`. Values are streamed by every adapter (console lines / NDJSON, MCP progress notifications, SSE events, HTTP NDJSON/SSE); cancelling unsubscribes. The package was renamed from `cohete/usecase` to `cohete/mcp`.
- PHP 8.2, 8.3, 8.4 and 8.5 tested in a Nix matrix (`nix flake check`); CI workflow.
