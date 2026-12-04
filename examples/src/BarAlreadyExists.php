<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

/** The app's OWN domain exception: it knows nothing about the library. The ErrorMapper translates it. */
final class BarAlreadyExists extends \DomainException
{
    public function __construct(public readonly string $slug)
    {
        parent::__construct("A bar with slug '$slug' already exists");
    }
}
