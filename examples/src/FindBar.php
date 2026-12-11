<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use React\Promise\PromiseInterface;

#[UseCase(name: 'bar:find', description: 'Finds a bar by its slug', readOnly: true, group: 'Bars', mcp: true, http: true)]
final class FindBar
{
    public function __construct(private readonly BarRepository $bars)
    {
    }

    /** @return PromiseInterface<array{slug: string, name: string, plan: string}> */
    public function __invoke(FindBarInput $in): PromiseInterface
    {
        return $this->bars->find($in->slug)->then(
            static fn (?array $bar): array => $bar ?? throw new BarNotFound($in->slug),
        );
    }
}
