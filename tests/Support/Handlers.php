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

#[UseCase(name: 'ping', description: 'Answers pong', readOnly: true, mcp: true)]
final class Ping
{
    public function __invoke(): PromiseInterface
    {
        return resolve(['pong' => true]);
    }
}

#[UseCase(name: 'math:divide', description: 'Divides a by b', mcp: true)]
final class Divide
{
    public function __invoke(DivideInput $in): PromiseInterface
    {
        return $in->b === 0
            ? reject(new RuleViolated('Cannot divide by zero', ['b' => 'Must not be zero'], 'division_by_zero', ['a' => $in->a]))
            : resolve(['result' => intdiv($in->a, $in->b)]);
    }
}

#[UseCase(name: 'profile:save', description: 'Saves a profile', mcp: true)]
final class SaveProfile
{
    public function __invoke(ProfileInput $in): PromiseInterface
    {
        return resolve(['name' => $in->name, 'level' => $in->level, 'city' => $in->address?->city, 'tags' => $in->tags]);
    }
}

#[UseCase(name: 'thing:find', description: 'Finds a thing', mcp: true)]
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

#[UseCase(name: 'boom', description: 'Fails with something unexpected', mcp: true)]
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

#[UseCase(name: 'vault:mint', description: 'Mints a token that is written to a file, never shown', result: Minted::class, mcp: true)]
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

/** Says who called it and through which channel: the Invocation the runner hands every handler that asks for it. */
#[UseCase(name: 'who:am-i', description: 'Who is calling', readOnly: true, mcp: true, http: true)]
final class WhoAmI
{
    public function __invoke(\Cohete\Mcp\Invocation $invocation): PromiseInterface
    {
        return resolve([
            'id' => $invocation->principal?->id,
            'name' => $invocation->principal?->name,
            'roles' => $invocation->principal?->roles,
            'channel' => $invocation->channel->value,
            'request_id' => $invocation->requestId,
        ]);
    }
}

/** Destructive: to run it you type the id of the thing again (`confirm`), in every channel. */
#[UseCase(name: 'thing:delete', description: 'Deletes a thing', destructive: true, confirm: 'id', idempotent: true, group: 'Things', mcp: true, http: true)]
final class DeleteThing
{
    public function __construct(private readonly Calls $calls)
    {
    }

    public function __invoke(IdInput $in, \Cohete\Mcp\Invocation $invocation): PromiseInterface
    {
        $this->calls->count++;

        return resolve(['deleted' => $in->id, 'by' => $invocation->principal?->name]);
    }
}

/** Destructive with no field to confirm: you confirm by typing the use case's own name. */
#[UseCase(name: 'things:purge', description: 'Deletes every thing', destructive: true, mcp: true, http: true)]
final class PurgeThings
{
    public function __construct(private readonly Calls $calls)
    {
    }

    public function __invoke(): PromiseInterface
    {
        $this->calls->count++;

        return resolve(['purged' => true]);
    }
}

/** Says nothing about mcp or http: it is only a console command (exposing is opt-in). */
#[UseCase(name: 'thing:quiet', description: 'Not exposed anywhere but the console')]
final class Quiet
{
    public function __invoke(): PromiseInterface
    {
        return resolve(['quiet' => true]);
    }
}

/** Has a result class: its output schema is derived from it, and the MCP result carries `structuredContent`. */
#[UseCase(name: 'ticket:issue', description: 'Issues a ticket', result: Ticket::class, mcp: true, group: 'Tickets')]
final class IssueTicket
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(new Ticket($in->id, "https://example.test/t/{$in->id}", new \DateTimeImmutable('2026-12-11T10:00:00+00:00'), 1250, null, Level::High, [new Address('Main St 1')]));
    }
}

/** Only principals with the role `auditor` see it or run it, in every channel. */
#[UseCase(name: 'ops:report', description: 'Report for auditors', readOnly: true, roles: ['auditor'], group: 'Ops', mcp: true, http: true)]
final class OpsReport
{
    public function __construct(private readonly Calls $calls)
    {
    }

    public function __invoke(): PromiseInterface
    {
        $this->calls->count++;

        return resolve(['report' => 'ok']);
    }
}

/** Takes a secret and sensitive data: the audit hook gets its input without them. */
#[UseCase(name: 'account:sign-in', description: 'Signs in', mcp: true, http: true)]
final class SignIn
{
    public function __invoke(SignInInput $in): PromiseInterface
    {
        return $in->name === 'ghost'
            ? reject(new NotFound("No account for {$in->name}"))
            : resolve(['signed_in' => $in->name]);
    }
}

/** Over HTTP with a result class: the catalog carries its output schema. */
#[UseCase(name: 'ticket:show', description: 'Shows a ticket', result: Ticket::class, readOnly: true, group: 'Tickets', http: true)]
final class ShowTicket
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(new Ticket($in->id, "https://example.test/t/{$in->id}", new \DateTimeImmutable('2026-12-11T10:00:00+00:00'), 1250, null, Level::High, []));
    }
}

/** Returns a one-time link: the result reaches the caller, never the OnInvoke hook. */
#[UseCase(name: 'link:issue', description: 'Issues a one-time link', result: OneTimeLink::class, mcp: true, http: true)]
final class IssueLink
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(new OneTimeLink("https://example.test/enter/{$in->id}/" . OneTimeLink::MARKER));
    }
}
