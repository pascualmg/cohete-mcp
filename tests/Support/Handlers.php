<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\UseCase;
use Cohete\Mcp\Error\Conflict;
use Cohete\Mcp\Error\NotFound;
use Cohete\Mcp\Error\RuleViolated;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

#[UseCase(name: 'ping', description: 'Answers pong', readOnly: true)]
final class Ping
{
    public function __invoke(): PromiseInterface
    {
        return resolve(['pong' => true]);
    }
}

#[UseCase(name: 'math:divide', description: 'Divides a by b')]
final class Divide
{
    public function __invoke(DivideInput $in): PromiseInterface
    {
        return $in->b === 0
            ? reject(new RuleViolated('Cannot divide by zero', ['b' => 'Must not be zero'], 'division_by_zero', ['a' => $in->a]))
            : resolve(['result' => intdiv($in->a, $in->b)]);
    }
}

#[UseCase(name: 'profile:save', description: 'Saves a profile')]
final class SaveProfile
{
    public function __invoke(ProfileInput $in): PromiseInterface
    {
        return resolve(['name' => $in->name, 'level' => $in->level, 'city' => $in->address?->city, 'tags' => $in->tags]);
    }
}

#[UseCase(name: 'thing:find', description: 'Finds a thing')]
final class FindThing
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return reject(new NotFound("Thing {$in->id} does not exist", ['id' => 'Unknown']));
    }
}

#[UseCase(name: 'thing:create', description: 'Creates a thing')]
final class CreateThing
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return reject(new Conflict("Thing {$in->id} already exists", ['id' => 'Taken'], 'id_taken'));
    }
}

#[UseCase(name: 'boom', description: 'Fails with something unexpected')]
final class Boom
{
    public function __invoke(): PromiseInterface
    {
        throw new \RuntimeException('SQLSTATE[42S02]: table secrets_internal not found at /srv/app/db.php');
    }
}

/** An exception of the app itself, mapped by the test's ErrorMapper. */
final class OutOfStock extends \DomainException
{
}

#[UseCase(name: 'stock:take', description: 'Takes stock')]
final class TakeStock
{
    public function __invoke(): PromiseInterface
    {
        return reject(new OutOfStock('No stock left'));
    }
}

#[UseCase(name: 'vault:mint', description: 'Mints a token that is written to a file, never shown', result: Minted::class)]
final class Mint
{
    public function __construct(private readonly Calls $calls)
    {
    }

    public function __invoke(MintedInput $in): PromiseInterface
    {
        $this->calls->count++;

        return resolve(new Minted($in->name, 'tok_' . bin2hex(random_bytes(8))));
    }
}

#[UseCase(name: 'vault:mint-fail', description: 'Mints and then fails', result: Minted::class)]
final class MintThatFails
{
    public function __invoke(MintedInput $in): PromiseInterface
    {
        return reject(new RuleViolated('Vault is sealed'));
    }
}

#[UseCase(name: 'vault:hidden', description: 'Not for MCP', mcp: false)]
final class NotForMcp
{
    public function __invoke(): PromiseInterface
    {
        return resolve('x');
    }
}

final readonly class TickerInput
{
    public function __construct(public int $max = 1000)
    {
    }
}

/** Streaming: emits until cancelled. `Calls::$count` says how many times the PRODUCER really emitted. */
#[UseCase(name: 'stream:ticker', description: 'Emits a progress value every 10 ms')]
final class Ticker
{
    public function __construct(private readonly Calls $calls)
    {
    }

    public function __invoke(TickerInput $in): \Rx\Observable
    {
        return \Rx\Observable::interval(10)
            ->take($in->max)
            ->doOnNext(function (): void {
                $this->calls->count++;
            })
            ->map(static fn (int $n): array => ['progress' => $n + 1, 'total' => $in->max]);
    }
}

/** Streaming: 3 progress values and then the result. */
#[UseCase(name: 'stream:steps', description: 'Three steps and a result')]
final class Steps
{
    public function __invoke(): \Rx\Observable
    {
        return \Rx\Observable::interval(5)
            ->take(3)
            ->map(static fn (int $n): array => ['progress' => $n + 1, 'total' => 3, 'message' => 'step ' . ($n + 1)])
            ->concat(\Rx\Observable::of(['done' => true]));
    }
}

/** Streaming that fails in the middle, with an exception of the app (mapped by the test's ErrorMapper). */
#[UseCase(name: 'stream:fails', description: 'Emits two values and fails on the third')]
final class FailsInTheMiddle
{
    public function __invoke(): \Rx\Observable
    {
        return \Rx\Observable::interval(5)
            ->take(3)
            ->map(static fn (int $n): array => $n === 2 ? throw new OutOfStock('No stock left') : ['n' => $n + 1]);
    }
}

/** Streaming with secrets: every value carries one, only the last one may end up (in the file). */
#[UseCase(name: 'stream:secrets', description: 'Emits tokens', result: Minted::class)]
final class StreamsSecrets
{
    public function __invoke(): \Rx\Observable
    {
        return \Rx\Observable::interval(5)
            ->take(2)
            ->map(static fn (int $n): Minted => new Minted('item-' . ($n + 1), 'tok_' . ($n + 1)));
    }
}
