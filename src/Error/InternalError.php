<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

/**
 * An unexpected failure. The adapters never show the original message (it may carry SQL, paths or
 * values): they show a generic one. The original is logged.
 */
final class InternalError extends UseCaseError
{
    public function __construct(string $message = 'Internal error', public readonly ?\Throwable $original = null)
    {
        parent::__construct($message);
    }

    public function kind(): ErrorKind
    {
        return ErrorKind::Internal;
    }
}
