<?php

declare(strict_types=1);

namespace Cohete\Mcp\Runner;

use Cohete\Mcp\Channel;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Invocation;
use Cohete\Mcp\Error\Cancelled;
use Cohete\Mcp\Error\InternalError;
use Cohete\Mcp\Error\RuleViolated;
use Cohete\Mcp\Error\UseCaseError;
use Cohete\Mcp\Error\ValidationFailed;
use Cohete\Mcp\Secret\FileSecretReservation;
use Cohete\Mcp\Secret\SecretReservation;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use Rx\ObservableInterface;
use Throwable;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Runs a use case the same way for every adapter: validate the raw input (and the confirmation of a destructive
 * use case), claim the secrets destination, invoke the handler with its Invocation, take the secrets out of the
 * result, and translate any failure into a UseCaseError.
 */
final class UseCaseRunner
{
    /** @param (\Closure(Throwable): ?UseCaseError)|null $errorMapper translates the app's own exceptions */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ?\Closure $errorMapper = null,
        private readonly ?SecretsDestination $secrets = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @param array<mixed> $input raw input: decoded JSON arguments or coerced console options
     * @param string|null $secretsFile explicit destination for the secrets (console `--secrets-file`)
     * @param Invocation|null $invocation who and through which channel; null = the console, nobody identified
     * @return PromiseInterface<Outcome> rejects ALWAYS with a UseCaseError
     */
    public function run(Definition $definition, array $input, ?string $secretsFile = null, ?Invocation $invocation = null): PromiseInterface
    {
        return $this->start($definition, $input, $secretsFile, null, $invocation)->outcome;
    }

    /**
     * Starts a use case and gives control over it. If the handler returns an Observable, every value it
     * emits goes to `$onItem($data, $index)` AS IT IS EMITTED (secrets already stripped); the final
     * outcome is the LAST value. Cancelling unsubscribes.
     *
     * @param array<mixed> $input
     * @param (\Closure(mixed, int): void)|null $onItem
     * @param Invocation|null $invocation who and through which channel; null = the console, nobody identified
     */
    public function start(Definition $definition, array $input, ?string $secretsFile = null, ?\Closure $onItem = null, ?Invocation $invocation = null): Execution
    {
        $reservation = null;
        try {
            $confirmation = null;
            if ($definition->destructive) {
                $confirmation = $input[Definition::CONFIRM] ?? null;
                unset($input[Definition::CONFIRM]);
            }
            $dto = $definition->input->map($input);
            if ($definition->destructive) {
                self::checkConfirmation($definition, $input, $confirmation);
            }
            $reservation = $this->reserveSecrets($definition, $input, $secretsFile);

            $handler = $this->container->get($definition->handler);
            \assert(is_callable($handler));
            $args = $definition->takesInput ? [$dto] : [];
            if ($definition->takesInvocation) {
                $args[] = $invocation ?? Invocation::of(Channel::Console);
            }
            RxScheduler::ensureDefault(); // before the handler: `Observable::interval()` needs a scheduler when it is CREATED
            $returned = $handler(...$args);
        } catch (Throwable $e) {
            $reservation?->discard();

            return new Execution(reject($this->toError($e)), static fn () => null);
        }

        if ($returned instanceof ObservableInterface) {
            return $this->subscribe($returned, $reservation, $onItem);
        }

        $promise = resolve($returned)->then(
            function (mixed $result) use ($reservation): Outcome {
                ['data' => $data, 'secrets' => $secrets] = ResultNormalizer::split($result);
                $reservation?->write($secrets);

                return new Outcome($data, $reservation?->destination());
            },
            function (Throwable $e) use ($reservation): never {
                $reservation?->discard();
                throw $this->toError($e);
            },
        )->then(null, fn (Throwable $e) => reject($this->toError($e)));

        return new Execution($promise, static fn () => null);
    }

    /**
     * Streaming use case. Secrets: an intermediate value is streamed WITHOUT its `#[Secret]` properties; only
     * the final value (the last one) has them written to the secrets file.
     */
    /** @param ObservableInterface<mixed> $observable */
    private function subscribe(ObservableInterface $observable, ?SecretReservation $reservation, ?\Closure $onItem): Execution
    {
        /** @var Deferred<Outcome> $deferred */
        $deferred = new Deferred();
        $settled = false;
        $state = new \stdClass(); // the last value seen, and whether there was any
        $state->has = false;
        $state->last = null;
        $index = 0;
        $subscription = null;

        $settle = function (\Closure $how) use (&$settled): void {
            if (!$settled) {
                $settled = true;
                $how();
            }
        };

        try {
            $subscription = $observable->subscribe(
                function (mixed $value) use ($state, &$index, &$settled, $onItem): void {
                    if ($settled) {
                        return;
                    }
                    $state->has = true;
                    $state->last = $value;
                    if ($onItem !== null) {
                        try {
                            $onItem(ResultNormalizer::split($value)['data'], $index++);
                        } catch (Throwable $e) {
                            $this->logger?->error('Streaming a value failed: ' . $e->getMessage(), ['exception' => $e]);
                        }
                    }
                },
                function (mixed $e) use ($settle, $reservation, $deferred): void {
                    $settle(function () use ($e, $reservation, $deferred): void {
                        $reservation?->discard();
                        $deferred->reject($this->toError($e instanceof Throwable ? $e : new \RuntimeException(get_debug_type($e))));
                    });
                },
                function () use ($settle, $reservation, $deferred, $state): void {
                    $settle(function () use ($reservation, $deferred, $state): void {
                        try {
                            ['data' => $data, 'secrets' => $secrets] = ResultNormalizer::split($state->has ? $state->last : null);
                            $reservation?->write($secrets);
                            $deferred->resolve(new Outcome($data, $reservation?->destination(), streamed: true));
                        } catch (Throwable $e) {
                            $reservation?->discard();
                            $deferred->reject($this->toError($e));
                        }
                    });
                },
            );
        } catch (Throwable $e) {
            $settle(function () use ($e, $reservation, $deferred): void {
                $reservation?->discard();
                $deferred->reject($this->toError($e));
            });
        }

        $cancel = function () use (&$subscription, $settle, $reservation, $deferred): void {
            $settle(function () use (&$subscription, $reservation, $deferred): void {
                $subscription?->dispose(); // the producer stops: nobody is looking
                $reservation?->discard();
                $deferred->reject(new Cancelled());
            });
        };

        return new Execution($deferred->promise(), $cancel);
    }

    /**
     * A destructive use case runs only if `confirm` repeats the value of the confirmed field (or the use case name).
     * Here, in the runner, so that no channel can skip it.
     *
     * @param array<mixed> $input
     */
    private static function checkConfirmation(Definition $d, array $input, mixed $given): void
    {
        $expected = $d->confirm !== null ? $input[$d->confirm] ?? null : $d->name;
        if ($given === null || $given === '') {
            throw new ValidationFailed("'{$d->name}' is destructive and must be confirmed", [Definition::CONFIRM => $d->confirmationHint()], 'confirmation_required');
        }
        if (!is_scalar($given) || !is_scalar($expected) || (string) $given !== (string) $expected) {
            throw new ValidationFailed("The confirmation of '{$d->name}' does not match", [Definition::CONFIRM => $d->confirmationHint()], 'confirmation_mismatch');
        }
    }

    /** Fails BEFORE running if the use case produces secrets and nobody said where they go. */
    /** @param array<mixed> $input */
    private function reserveSecrets(Definition $d, array $input, ?string $explicit): ?SecretReservation
    {
        if ($d->resultClass === null || !ResultNormalizer::declaresSecrets($d->resultClass)) {
            return null;
        }
        $path = $explicit ?? $this->secrets?->pathFor($d, $input);
        if ($path === null || $path === '') {
            throw new RuleViolated(
                "'{$d->name}' produces secrets and they are never shown: give a destination file (console: --secrets-file) or configure a SecretsDestination.",
                ['secrets_file' => 'Required'],
                'secrets_destination_missing',
            );
        }

        return FileSecretReservation::reserve($path);
    }

    public function toError(Throwable $e): UseCaseError
    {
        if ($e instanceof UseCaseError) {
            return $e;
        }
        $mapped = $this->errorMapper !== null ? ($this->errorMapper)($e) : null;
        if ($mapped !== null) {
            return $mapped;
        }
        $this->logger?->error('Use case failed: ' . $e->getMessage(), ['exception' => $e]);

        return new InternalError(original: $e);
    }
}
