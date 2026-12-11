<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use PhpMcp\Schema\Result\CallToolResult;
use PhpMcp\Schema\Tool;
use PHPUnit\Framework\TestCase;

/**
 * php-mcp/schema 1.0 does not model `outputSchema` (Tool) nor `structuredContent` (CallToolResult), so we add them in
 * `UseCaseTool` and `StructuredToolResult`. When upstream models them, this goes red: drop our subclasses.
 */
final class UpstreamCanaryTest extends TestCase
{
    /** The constructor parameters we subclass against. */
    private const TOOL = ['name', 'inputSchema', 'description', 'annotations'];
    private const CALL_TOOL_RESULT = ['content', 'isError'];

    /** @return list<string> */
    private static function parameters(string $class): array
    {
        return array_map(static fn (\ReflectionParameter $p) => $p->getName(), (new \ReflectionMethod($class, '__construct'))->getParameters());
    }

    public function test_when_php_mcp_models_output_schema_then_drop_our_subclasses(): void
    {
        // When
        $tool = self::parameters(Tool::class);
        $result = self::parameters(CallToolResult::class);

        // Then
        $this->assertSame(self::TOOL, $tool, 'php-mcp/schema Tool changed its constructor. If it now has `outputSchema`, delete Cohete\Mcp\Transport\UseCaseTool and pass the schema to Tool; then relax the ~ pin in composer.json.');
        $this->assertSame(self::CALL_TOOL_RESULT, $result, 'php-mcp/schema CallToolResult changed its constructor. If it now has `structuredContent`, delete Cohete\Mcp\Transport\StructuredToolResult and use CallToolResult; then relax the ~ pin in composer.json.');
    }
}
