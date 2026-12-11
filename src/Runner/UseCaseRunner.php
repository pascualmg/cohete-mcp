<?php

declare(strict_types=1);

namespace Cohete\Mcp\Runner;

use Cohete\Mcp\Channel;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Invocation;
use Cohete\Mcp\InvocationResult;
use Cohete\Mcp\InvocationStatus;
use Cohete\Mcp\OnInvoke;
use Cohete\Mcp\Error\NotFound;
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
 * Runs a use case the same way for every adapter: check that the principal may run it (`roles`), validate the raw
 * input (and the confirmation of a destructive use case), claim the secrets destination, invoke the handler with its
 * Invocation, take the secrets out of the result, translate any failure into a UseCaseError, and tell the OnInvoke
 * hook how it ended (sanitized input).
 */
final class UseCaseRunner
{
    /** @param (\Closure(Throwable): ?UseCaseError)|null $errorMapper translates the app's own exceptions */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly ?\Closure $errorMapper = null,
        private readonly ?SecretsDestination $secrets = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?OnInvoke $onInvoke = null,
    ) {
    }

    /**
     * What a caller gets for a use case that does not exist, or that it may not see: the same error, so that
     * nobody learns by trying what exists for others.
     */
    public static function unknown(string $name): NotFound
    {
        return new NotFound("Unknown use case '$name'", [], 'unknown_use_case');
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
        $invocation ??= Invocation::of(Channel::Console);
        $report = $this->reporter($definition, $input, $invocation);
        $reservation = null;
        $ran = false;
        try {
            // First of all: what it may not see does not exist for it, whatever its input says.
            if (!$definition->allows($invocation->principal)) {
                throw self::unknown($definition->name);
            }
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
                $args[] = $invocation;
            }
            RxScheduler::ensureDefault(); // before the handler: `Observable::interval()` needs a scheduler when it is CREATED
            $ran = true;
            $returned = $handler(...$args);
        } catch (Throwable $e) {
            $reservation?->discard();
            $error = $this->toError($e);
            $report($ran ? InvocationStatus::Failed : InvocationStatus::Rejected, $error);

            return new Execution(reject($error), static fn () => null);
        }

        if ($returned instanceof ObservableInterface) {
            return $this->subscribe($returned, $reservation, $onItem, $report);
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
        )->then(
            static function (Outcome $outcome) use ($report): Outcome {
                $report(InvocationStatus::Ok);

                return $outcome;
            },
            function (Throwable $e) use ($report): never {
                $error = $this->toError($e);
                $report(InvocationStatus::Failed, $error);
                throw $error;
            },
        );

        return new Execution($promise, static fn () => null);
    }

    /**
     * Tells the OnInvoke hook how the invocation ended, ONCE. The input it gets is sanitized; a failing hook is logged
     * and does not touch the call.
     *
     * @param array<mixed> $raw
     * @return \Closure(InvocationStatus, ?UseCaseError=): void
     */
    private function reporter(Definition $definition, array $raw, Invocation $invocation): \Closure
    {
        if ($this->onInvoke === null) {
            return static function (InvocationStatus $status, ?UseCaseError $error = null): void {
            };
        }
        $started = hrtime(true);
        $reported = false;

        return function (InvocationStatus $status, ?UseCaseError $error = null) use ($definition, $raw, $invocation, $started, &$reported): void {
            if ($reported) {
                return;
            }
            $reported = true;
            try {
                ($this->onInvoke)($definition, $invocation->principal, $invocation->channel, new InvocationResult(
                    $status,
                    $definition->input->sanitize($raw),
                    $invocation->requestId,
                    (hrtime(true) - $started) / 1e6,
                    $error?->toArray(),
                ));
            } catch (Throwable $e) {
                $this->logger?->error('The OnInvoke hook failed: ' . $e->getMessage(), ['exception' => $e]);
            }
        };
    }

    /**
     * Streaming use case. Secrets: an intermediate value is streamed WITHOUT its `#[Secret]` properties; only
     * the final value (the last one) has them written to the secrets file.
     */
    /**
     * @param ObservableInterface<mixed> $observable
     * @param \Closure(InvocationStatus, ?UseCaseError=): void $report
     */
    private function subscribe(ObservableInterface $observable, ?SecretReservation $reservation, ?\Closure $onItem, \Closure $report): Execution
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
                function (mixed $e) use ($settle, $reservation, $deferred, $report): void {
                    $settle(function () use ($e, $reservation, $deferred, $report): void {
                        $reservation?->discard();
                        $error = $this->toError($e instanceof Throwable ? $e : new \RuntimeException(get_debug_type($e)));
                        $report(InvocationStatus::Failed, $error);
                        $deferred->reject($error);
                    });
                },
                function () use ($settle, $reservation, $deferred, $state, $report): void {
                    $settle(function () use ($reservation, $deferred, $state, $report): void {
                        try {
                            ['data' => $data, 'secrets' => $secrets] = ResultNormalizer::split($state->has ? $state->last : null);
                            $reservation?->write($secrets);
                            $report(InvocationStatus::Ok);
                            $deferred->resolve(new Outcome($data, $reservation?->destination(), streamed: true));
                        } catch (Throwable $e) {
                            $reservation?->discard();
                            $error = $this->toError($e);
                            $report(InvocationStatus::Failed, $error);
                            $deferred->reject($error);
                        }
                    });
                },
            );
        } catch (Throwable $e) {
            $settle(function () use ($e, $reservation, $deferred, $report): void {
                $reservation?->discard();
                $error = $this->toError($e);
                $report(InvocationStatus::Failed, $error);
                $deferred->reject($error);
            });
        }

        $cancel = function () use (&$subscription, $settle, $reservation, $deferred, $report): void {
            $settle(function () use (&$subscription, $reservation, $deferred, $report): void {
                $subscription?->dispose(); // the producer stops: nobody is looking
                $reservation?->discard();
                $error = new Cancelled();
                $report(InvocationStatus::Cancelled, $error);
                $deferred->reject($error);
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
