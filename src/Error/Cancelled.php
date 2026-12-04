<?php

declare(strict_types=1);

namespace Cohete\Mcp\Error;

/** The caller cancelled while the use case was running. A streaming use case was unsubscribed. */
final class Cancelled extends UseCaseError
{
    public function __construct(string $message = 'Cancelled by the client')
    {
        parent::__construct($message, [], 'cancelled');
    }

    public function kind(): ErrorKind
    {
        return ErrorKind::Cancelled;
    }
}
