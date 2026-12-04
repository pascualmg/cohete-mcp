<?php

declare(strict_types=1);

namespace Cohete\UseCase\Error;

/** The four families of domain error every adapter reports in the same way, plus the unexpected one. */
enum ErrorKind: string
{
    case Validation = 'validation';
    case NotFound = 'not_found';
    case Conflict = 'conflict';
    case RuleViolated = 'rule_violated';
    case Internal = 'internal';

    /** Console exit code. 0 is success; 1 is anything unexpected. */
    public function exitCode(): int
    {
        return match ($this) {
            self::Internal => 1,
            self::Validation => 2,
            self::NotFound => 3,
            self::Conflict => 4,
            self::RuleViolated => 5,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::Validation => 400,
            self::NotFound => 404,
            self::Conflict => 409,
            self::RuleViolated => 422,
            self::Internal => 500,
        };
    }
}
