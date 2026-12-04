<?php

declare(strict_types=1);

namespace Cohete\Mcp\Runner;

use React\Promise\PromiseInterface;

/**
 * A use case in flight. `outcome` settles with the final Outcome (or rejects with a UseCaseError);
 * `cancel()` stops the work: a streaming use case is UNSUBSCRIBED from its Observable (so the
 * producer stops), the secrets file is discarded, and `outcome` rejects with `Cancelled`.
 * Cancelling something already settled does nothing.
 */
final class Execution
{
    /**
     * @param PromiseInterface<Outcome> $outcome
     * @param \Closure(): void $cancel
     */
    public function __construct(public readonly PromiseInterface $outcome, private readonly \Closure $cancel)
    {
    }

    public function cancel(): void
    {
        ($this->cancel)();
    }
}
