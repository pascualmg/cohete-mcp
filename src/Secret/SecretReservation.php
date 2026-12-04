<?php

declare(strict_types=1);

namespace Cohete\UseCase\Secret;

/** A secrets destination claimed BEFORE the use case runs. */
interface SecretReservation
{
    /** Where the secrets will be (or were) written. For reporting: it never contains a secret. */
    public function destination(): string;

    /** @param array<string, string> $secrets name => value */
    public function write(array $secrets): void;

    /** The use case failed: leave nothing behind. */
    public function discard(): void;
}
