<?php

declare(strict_types=1);

namespace Cohete\UseCase\Mcp;

use Cohete\UseCase\Catalog;
use Cohete\UseCase\Definition;
use Cohete\UseCase\Error\UseCaseError;
use Cohete\UseCase\Runner\UseCaseRunner;
use PhpMcp\Schema\Content\TextContent;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Request\ListToolsRequest;
use PhpMcp\Schema\Result\CallToolResult;
use PhpMcp\Schema\Result\ListToolsResult;
use PhpMcp\Schema\Tool;
use PhpMcp\Schema\ToolAnnotations;
use PhpMcp\Server\Configuration;
use PhpMcp\Server\Dispatcher;
use PhpMcp\Server\Exception\McpServerException;
use PhpMcp\Server\Registry;
use PhpMcp\Server\Session\SubscriptionManager;

use function React\Async\await;

/**
 * Serves `tools/list` and `tools/call` from the use case Catalog instead of php-mcp's registry.
 *
 * - Only the allowed use cases are listed AND callable: a tool that is not listed does not exist.
 * - The arguments are validated by the same InputSpec as the console, so a validation error comes back
 *   as a tool result with `fields`, which a model can read and correct, not as an opaque JSON-RPC error.
 * - Every failure is a UseCaseError rendered the same way: `isError: true` and `{"error": {...}}`.
 */
final class UseCaseDispatcher extends Dispatcher
{
    /** @var array<string, Definition> */
    private array $tools = [];

    /** @param list<string>|null $allowed */
    public function __construct(
        Configuration $configuration,
        Registry $registry,
        SubscriptionManager $subscriptionManager,
        private readonly Catalog $catalog,
        private readonly UseCaseRunner $runner,
        ?array $allowed = null,
    ) {
        parent::__construct($configuration, $registry, $subscriptionManager);

        foreach ($allowed ?? [] as $name) {
            if ($catalog->get($name) === null && $catalog->getByMcpName($name) === null) {
                throw new \InvalidArgumentException("The tool allowlist names '$name', which is not a registered use case");
            }
        }
        foreach ($catalog->all() as $def) {
            $listed = $allowed === null || in_array($def->name, $allowed, true) || in_array($def->mcpName(), $allowed, true);
            if ($def->mcp && $listed) {
                $this->tools[$def->mcpName()] = $def;
            }
        }
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return array_keys($this->tools);
    }

    public function handleToolList(ListToolsRequest $request): ListToolsResult
    {
        $tools = [];
        foreach ($this->tools as $name => $def) {
            $tools[] = Tool::make(
                $name,
                $def->input->jsonSchema(),
                $def->description !== '' ? $def->description : null,
                ToolAnnotations::make(readOnlyHint: $def->readOnly),
            );
        }

        return new ListToolsResult($tools, null);
    }

    public function handleToolCall(CallToolRequest $request): CallToolResult
    {
        $def = $this->tools[$request->name] ?? null;
        if ($def === null) {
            throw McpServerException::invalidParams("Unknown tool '{$request->name}'");
        }

        try {
            $outcome = await($this->runner->run($def, $request->arguments));

            return CallToolResult::success([new TextContent($this->encode($outcome->toPayload() ?? new \stdClass()))]);
        } catch (\Throwable $e) {
            $error = $this->runner->toError($e);

            return CallToolResult::error([new TextContent($this->encode(['error' => $error->toArray()]))]);
        }
    }

    private function encode(mixed $payload): string
    {
        return json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
