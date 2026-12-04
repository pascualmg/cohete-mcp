<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

/** Something the use case needs does not exist. */
final class NotFound extends UseCaseError
{
    public function kind(): ErrorKind
    {
        return ErrorKind::NotFound;
    }
}
