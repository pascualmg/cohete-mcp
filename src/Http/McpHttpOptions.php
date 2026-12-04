<?php

declare(strict_types=1);

namespace Cohete\UseCase\Http;

use Cohete\UseCase\Mcp\Authenticator;

/**
 * How the MCP SSE endpoints (and the HTTP use case endpoint) are protected and shaped.
 *
 * - authenticator: REQUIRED, no default. A server cannot be built open by mistake.
 * - allowedOrigins: browsers send `Origin`; a request with an Origin not in this list gets 403
 *   (protects a local server from DNS rebinding). MCP clients are not browsers and send none.
 * - messagePath: where the client POSTs its messages; announced in the `endpoint` SSE event.
 * - publicBaseUrl: `https://mcp.example.com` if the app sits behind a proxy and the URL announced to the
 *   client must not be derived from the request.
 * - maxClients: simultaneous SSE connections (legacy) or Streamable HTTP sessions; beyond that, 503.
 * - legacySse: serve the old two-endpoint SSE transport (`/mcp/sse` + `/mcp/message`). Off by default: the
 *   Streamable HTTP endpoint (`/mcp`) is the current transport of the MCP spec. With it off, the legacy
 *   handlers answer 404.
 */
final readonly class McpHttpOptions
{
    /** @param list<string> $allowedOrigins */
    public function __construct(
        public Authenticator $authenticator,
        public string $messagePath = '/mcp/message',
        public array $allowedOrigins = [],
        public ?string $publicBaseUrl = null,
        public int $maxClients = 64,
        public float $keepaliveSeconds = 15.0,
        public bool $legacySse = false,
    ) {
    }
}
