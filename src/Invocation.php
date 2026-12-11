<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/**
 * One call of a use case: who (`principal`, null if nobody was identified), through which adapter (`channel`) and a
 * request id unique to this call (for logs). The runner passes it as the OPTIONAL second argument of `__invoke`
 * (or the only one, for a use case without input):
 *
 *     public function __invoke(UnpublishBarInput $in, Invocation $invocation): PromiseInterface
 */
final readonly class Invocation
{
    public function __construct(
        public ?Principal $principal,
        public Channel $channel,
        public string $requestId,
    ) {
    }

    public static function of(Channel $channel, ?Principal $principal = null): self
    {
        return new self($principal, $channel, bin2hex(random_bytes(16)));
    }
}
