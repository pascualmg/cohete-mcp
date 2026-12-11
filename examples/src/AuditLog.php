<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Channel;
use Cohete\Mcp\Definition;
use Cohete\Mcp\InvocationResult;
use Cohete\Mcp\OnInvoke;
use Cohete\Mcp\Principal;

/**
 * EXAMPLE of an OnInvoke hook: one JSON line per invocation (who, what, through which channel, how it ended) appended
 * to a file. Rejected and failed calls too. The input it gets is already sanitized: no secrets, no sensitive fields.
 * It is a log, not the truth: what a use case decided belongs in its own events, written in its own transaction.
 */
final class AuditLog implements OnInvoke
{
    public function __construct(private readonly ?string $file)
    {
    }

    public function __invoke(Definition $definition, ?Principal $principal, Channel $channel, InvocationResult $result): void
    {
        if ($this->file === null) {
            return;
        }
        file_put_contents($this->file, json_encode([
            'use_case' => $definition->name,
            'principal' => $principal?->id,
            'channel' => $channel->value,
            'status' => $result->status->value,
            'error' => $result->error['code'] ?? $result->error['kind'] ?? null,
            'input' => $result->input,
            'request_id' => $result->requestId,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    }
}
