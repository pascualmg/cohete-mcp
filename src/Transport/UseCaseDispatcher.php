<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Catalog;
use Cohete\Mcp\Channel;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Invocation;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Runner\UseCaseRunner;
use Cohete\Mcp\Runner\Execution;
use PhpMcp\Schema\Content\TextContent;
use PhpMcp\Schema\JsonRpc\Notification;
use PhpMcp\Schema\JsonRpc\Request;
use PhpMcp\Schema\JsonRpc\Result;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Request\ListToolsRequest;
use PhpMcp\Schema\Result\CallToolResult;
use PhpMcp\Schema\Result\ListToolsResult;
use PhpMcp\Schema\ToolAnnotations;
use PhpMcp\Server\Configuration;
use PhpMcp\Server\Dispatcher;
use PhpMcp\Server\Exception\McpServerException;
use PhpMcp\Server\Registry;
use PhpMcp\Server\Contracts\SessionInterface;
use PhpMcp\Server\Session\SubscriptionManager;

use function React\Async\await;

/**
 * Serves `tools/list` and `tools/call` from the use case Catalog instead of php-mcp's registry.
 *
 * - Only the allowed use cases are listed AND callable: a tool that is not listed does not exist. Allowed means
 *   `mcp: true`, in the allowlist, and (`roles`) for the principal of the session: `tools/list` is per session.
 * - The arguments are validated by the same InputSpec as the console, so a validation error comes back
 *   as a tool result with `fields`, which a model can read and correct, not as an opaque JSON-RPC error.
 * - Every failure is a UseCaseError rendered the same way: `isError: true` and `{"error": {...}}`.
 * - The use case gets an Invocation with channel `mcp` and the Principal of the session (see `setPrincipals`).
 * - A use case with an output schema publishes it (`outputSchema`) and answers with `structuredContent` too.
 */
final class UseCaseDispatcher extends Dispatcher
{
    /** @var array<string, Definition> */
    private array $tools = [];
    /** @var array<string, array<string, Execution>> session id => request id => call in flight */
    private array $inflight = [];
    private ?\Closure $notifier = null;
    /** @var \Closure(string|null): ?Principal */
    private \Closure $principals;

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
        $this->principals = static fn (?string $sessionId): ?Principal => null;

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

    /** The tools for the principal of no session: stdio, or a direct call. */
    public function handleToolList(ListToolsRequest $request): ListToolsResult
    {
        return $this->toolsFor(($this->principals)(null));
    }

    private function toolsFor(?Principal $principal): ListToolsResult
    {
        $tools = [];
        foreach ($this->tools as $name => $def) {
            if (!$def->allows($principal)) {
                continue;
            }
            $tools[] = new UseCaseTool(
                $name,
                $def->inputSchema(),
                $def->description !== '' ? $def->description : null,
                // destructiveHint / idempotentHint only mean something when the tool writes (MCP spec).
                $def->readOnly
                    ? ToolAnnotations::make(readOnlyHint: true)
                    : ToolAnnotations::make(readOnlyHint: false, destructiveHint: $def->destructive, idempotentHint: $def->idempotent),
                $def->outputSchema,
            );
        }

        return new ListToolsResult($tools, null);
    }

    public function handleRequest(Request $request, SessionInterface $session): Result
    {
        if ($request->method === 'tools/call') {
            return $this->callTool(CallToolRequest::fromRequest($request), $session->getId(), $request->id);
        }
        if ($request->method === 'tools/list') {
            return $this->toolsFor(($this->principals)($session->getId()));
        }

        return parent::handleRequest($request, $session);
    }

    public function handleNotification(Notification $notification, SessionInterface $session): void
    {
        if ($notification->method === 'notifications/cancelled') {
            $this->cancel($session->getId(), (string) ($notification->params['requestId'] ?? ''));

            return;
        }
        parent::handleNotification($notification, $session);
    }

    /** Who is behind a session: `fn (?string $sessionId): ?Principal`. Without it, nobody is identified. */
    public function setPrincipals(\Closure $principals): void
    {
        $this->principals = $principals;
    }

    /** Receives the messages a running use case sends the client (progress): `fn (Message, sessionId, requestId)`. */
    public function setNotifier(\Closure $notifier): void
    {
        $this->notifier = $notifier;
    }

    /** Cancels one call in flight: its Observable is unsubscribed. */
    public function cancel(string $sessionId, string $requestId): bool
    {
        $execution = $this->inflight[$sessionId][$requestId] ?? null;
        $execution?->cancel();

        return $execution !== null;
    }

    /** The client is gone: everything it had running stops. */
    public function cancelSession(string $sessionId): void
    {
        foreach ($this->inflight[$sessionId] ?? [] as $execution) {
            $execution->cancel();
        }
    }

    public function handleToolCall(CallToolRequest $request): CallToolResult
    {
        return $this->callTool($request, null, null);
    }

    private function callTool(CallToolRequest $request, ?string $sessionId, string|int|null $requestId): CallToolResult
    {
        $def = $this->tools[$request->name] ?? null;
        if ($def === null) {
            throw McpServerException::invalidParams("Unknown tool '{$request->name}'");
        }
        $invocation = Invocation::of(Channel::Mcp, ($this->principals)($sessionId));
        if (!$def->allows($invocation->principal)) {
            // The runner refuses it too, and so the OnInvoke hook sees the attempt; the client sees an unknown tool.
            $this->runner->start($def, $request->arguments, null, null, $invocation)->outcome->then(null, static fn () => null);
            throw McpServerException::invalidParams("Unknown tool '{$request->name}'");
        }

        // A streaming use case reports every value it emits as `notifications/progress`, if the client asked
        // for progress (`_meta.progressToken`). Without a token the values are not sent: only the final result.
        $token = $request->_meta['progressToken'] ?? null;
        $onItem = null;
        if ($token !== null && $this->notifier !== null && $sessionId !== null && $requestId !== null) {
            $notifier = $this->notifier;
            $onItem = function (mixed $data, int $index) use ($token, $notifier, $sessionId, $requestId): void {
                ['progress' => $progress, 'total' => $total, 'message' => $message] = $this->progressOf($data, $index);
                // Built by hand: php-mcp/schema's ProgressNotification leaves token, progress, total and message out of `params`.
                $params = ['progressToken' => $token, 'progress' => $progress, 'message' => $message];
                if ($total !== null) {
                    $params['total'] = $total;
                }
                $notifier(new Notification('2.0', 'notifications/progress', $params), $sessionId, $requestId);
            };
        }

        $execution = $this->runner->start($def, $request->arguments, null, $onItem, $invocation);
        if ($sessionId !== null && $requestId !== null) {
            $this->inflight[$sessionId][(string) $requestId] = $execution;
        }
        try {
            $outcome = await($execution->outcome);
            $payload = $outcome->toPayload() ?? new \stdClass();
            $text = new TextContent($this->encode($payload));
            if ($def->outputSchema !== null && (is_array($payload) || $payload instanceof \stdClass)) {
                return new StructuredToolResult($text, $payload === [] ? new \stdClass() : $payload);
            }

            return CallToolResult::success([$text]);
        } catch (\Throwable $e) {
            $error = $this->runner->toError($e);

            return CallToolResult::error([new TextContent($this->encode(['error' => $error->toArray()]))]);
        } finally {
            if ($sessionId !== null && $requestId !== null) {
                unset($this->inflight[$sessionId][(string) $requestId]);
                if (($this->inflight[$sessionId] ?? []) === []) {
                    unset($this->inflight[$sessionId]);
                }
            }
        }
    }

    /**
     * An emitted value as MCP progress. By convention a value like `['progress' => 40, 'total' => 100, 'message' => 'x']`
     * carries its own numbers; any other value counts 1, 2, 3... and goes (as JSON) in `message`.
     *
     * @return array{progress: float, total: ?float, message: string}
     */
    private function progressOf(mixed $data, int $index): array
    {
        if (is_array($data) && isset($data['progress']) && is_numeric($data['progress'])) {
            return [
                'progress' => (float) $data['progress'],
                'total' => isset($data['total']) && is_numeric($data['total']) ? (float) $data['total'] : null,
                'message' => isset($data['message']) && is_string($data['message']) ? $data['message'] : $this->encode($data),
            ];
        }

        return ['progress' => (float) ($index + 1), 'total' => null, 'message' => is_string($data) ? $data : $this->encode($data)];
    }

    private function encode(mixed $payload): string
    {
        return json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
