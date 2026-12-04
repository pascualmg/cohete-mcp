<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

/** The operation clashes with the current state (duplicate, version mismatch). */
final class Conflict extends UseCaseError
{
    public function kind(): ErrorKind
    {
        return ErrorKind::Conflict;
    }
}
