<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

/**
 * - tools: allowlist of use cases (by name, `bar:register` or `bar_register`) exposed as MCP tools.
 *   null = every use case marked `mcp: true`. Restrict it for anything reachable from the network.
 */
final readonly class McpOptions
{
    /** @param list<string>|null $tools */
    public function __construct(
        public string $serverName = 'cohete-mcp',
        public string $serverVersion = '0.1.0',
        public ?array $tools = null,
        public ?string $instructions = null,
    ) {
    }
}
