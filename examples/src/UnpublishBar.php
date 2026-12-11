<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use Cohete\Mcp\Invocation;
use React\Promise\PromiseInterface;

/**
 * A DESTRUCTIVE use case: it only runs if the caller types the slug again (`--confirm demo`, `"confirm": "demo"`), in
 * every channel; the runner checks it. It asks for the Invocation to say WHO did it, and its result class gives the
 * output schema (a `uri` and a `date-time`), published as the MCP `outputSchema`. Only principals with the role
 * `platform` see it (`GET /commands`, `tools/list`) or run it.
 */
#[UseCase(
    name: 'bar:unpublish',
    description: 'Takes a bar\'s web offline',
    result: BarUnpublished::class,
    destructive: true,
    confirm: 'slug',
    idempotent: true,
    group: 'Bars',
    roles: ['platform'],
    mcp: true,
    http: true,
)]
final class UnpublishBar
{
    public function __construct(private readonly BarRepository $bars)
    {
    }

    /** @return PromiseInterface<BarUnpublished> */
    public function __invoke(FindBarInput $in, Invocation $invocation): PromiseInterface
    {
        return $this->bars->unpublish($in->slug)->then(
            static fn (bool $found): BarUnpublished => $found
                ? new BarUnpublished($in->slug, "https://example.test/{$in->slug}", new \DateTimeImmutable(), $invocation->principal?->name)
                : throw new BarNotFound($in->slug),
        );
    }
}
