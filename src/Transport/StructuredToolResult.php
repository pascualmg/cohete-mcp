<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use PhpMcp\Schema\Content\TextContent;
use PhpMcp\Schema\Result\CallToolResult;

/**
 * A successful tool result of a use case with an output schema: `structuredContent` (MCP 2025-06-18) carries the
 * result as an object, and the text content carries the same JSON for clients that only read text.
 */
final class StructuredToolResult extends CallToolResult
{
    /** @param array<string, mixed>|\stdClass $structuredContent */
    public function __construct(TextContent $text, public readonly array|\stdClass $structuredContent)
    {
        parent::__construct([$text], false);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [...parent::toArray(), 'structuredContent' => $this->structuredContent];
    }
}
