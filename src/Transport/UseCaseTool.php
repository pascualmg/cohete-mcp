<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use PhpMcp\Schema\Tool;
use PhpMcp\Schema\ToolAnnotations;

/** php-mcp/schema's Tool plus the `outputSchema` of the MCP spec (2025-06-18), which php-mcp 3.3 does not model. */
final class UseCaseTool extends Tool
{
    /**
     * @param array<string, mixed> $inputSchema
     * @param array<string, mixed>|null $outputSchema
     */
    public function __construct(string $name, array $inputSchema, ?string $description, ?ToolAnnotations $annotations, public readonly ?array $outputSchema = null)
    {
        parent::__construct($name, $inputSchema, $description, $annotations);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = parent::toArray();
        if ($this->outputSchema !== null) {
            $data['outputSchema'] = $this->outputSchema;
        }

        return $data;
    }
}
