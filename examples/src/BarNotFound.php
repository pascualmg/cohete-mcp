<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

final class BarNotFound extends \DomainException
{
    public function __construct(public readonly string $slug)
    {
        parent::__construct("There is no bar '$slug'");
    }
}
