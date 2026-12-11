<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use React\Promise\PromiseInterface;

/** The whole declaration of the use case. Console for free; MCP because it says `mcp: true` (exposing is opt-in). */
#[UseCase(name: 'bar:register', description: 'Registers a bar and generates its password (written to a 0600 file, never printed)', result: BarRegistered::class, group: 'Bars', mcp: true)]
final class RegisterBar
{
    public function __construct(private readonly BarRepository $bars)
    {
    }

    /** @return PromiseInterface<BarRegistered> */
    public function __invoke(RegisterBarInput $in): PromiseInterface
    {
        return $this->bars->save($in->slug, $in->name, $in->plan)->then(
            static fn (): BarRegistered => new BarRegistered($in->slug, $in->plan->value, bin2hex(random_bytes(12))),
        );
    }
}
