<?php

declare(strict_types=1);

namespace Cohete\UseCase\Runner;

use Cohete\UseCase\Definition;
use Cohete\UseCase\Error\InternalError;
use Cohete\UseCase\Error\RuleViolated;
use Cohete\UseCase\Error\UseCaseError;
use Cohete\UseCase\Secret\FileSecretReservation;
use Cohete\UseCase\Secret\SecretReservation;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Runs a use case the same way for every adapter: validate the raw input, claim the secrets destination,
 * invoke the handler, take the secrets out of the result, and translate any failure into a UseCaseError.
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
     * @return PromiseInterface<Outcome> rejects ALWAYS with a UseCaseError
     */
    public function run(Definition $definition, array $input, ?string $secretsFile = null): PromiseInterface
    {
        $reservation = null;
        try {
            $dto = $definition->input->map($input);
            $reservation = $this->reserveSecrets($definition, $input, $secretsFile);

            $handler = $this->container->get($definition->handler);
            \assert(is_callable($handler));
            $returned = $definition->input->isEmpty() ? $handler() : $handler($dto);
        } catch (Throwable $e) {
            $reservation?->discard();

            return reject($this->toError($e));
        }

        return resolve($returned)->then(
            function (mixed $result) use ($reservation): Outcome {
                ['data' => $data, 'secrets' => $secrets] = ResultNormalizer::split($result);
                if ($reservation !== null) {
                    $reservation->write($secrets);
                }

                return new Outcome($data, $reservation?->destination());
            },
            function (Throwable $e) use ($reservation): never {
                $reservation?->discard();
                throw $this->toError($e);
            },
        )->then(null, fn (Throwable $e) => reject($this->toError($e)));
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
