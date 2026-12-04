<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

/** A business rule forbids the operation. */
final class RuleViolated extends UseCaseError
{
    public function kind(): ErrorKind
    {
        return ErrorKind::RuleViolated;
    }
}
