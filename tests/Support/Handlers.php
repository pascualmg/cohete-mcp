<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

use Cohete\UseCase\Attribute\UseCase;
use Cohete\UseCase\Error\Conflict;
use Cohete\UseCase\Error\NotFound;
use Cohete\UseCase\Error\RuleViolated;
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
