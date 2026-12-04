<?php

declare(strict_types=1);

namespace Cohete\Mcp\Error;

/** The input is malformed. Carries the error per field. */
final class ValidationFailed extends UseCaseError
{
    public function kind(): ErrorKind
    {
        return ErrorKind::Validation;
    }
}
