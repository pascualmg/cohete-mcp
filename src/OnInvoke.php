<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/**
 * Called once per invocation of a use case, in every channel, when it ends: succeeded, REJECTED before running
 * (invalid input, missing confirmation, a principal without the role, no secrets destination) or FAILED while running,
 * or cancelled. For an audit line: who tried what, through which channel and how it ended.
 *
 * It is NOT a source of truth (it runs after the fact, outside any transaction of the use case) and it cannot change
 * the outcome. `$result->input` is sanitized: no `#[Secret]`, no `#[Field(sensitive: true)]`, no unknown keys, no
 * `confirm`. The result data is not given: write what the use case decided in its own events.
 *
 * Keep it quick and synchronous, or fire and forget: it runs on the event loop. If it throws, the call is not affected;
 * the failure is logged.
 */
interface OnInvoke
{
    public function __invoke(Definition $definition, ?Principal $principal, Channel $channel, InvocationResult $result): void;
}
