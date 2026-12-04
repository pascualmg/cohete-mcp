<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

use Cohete\UseCase\Attribute\UseCase;
use React\Promise\PromiseInterface;

/** The whole declaration of the use case. Console and MCP come for free. */
#[UseCase(name: 'bar:register', description: 'Registers a bar and generates its password (written to a 0600 file, never printed)', result: BarRegistered::class)]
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
