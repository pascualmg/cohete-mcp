<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

final readonly class DivideInput
{
    public function __construct(public int $a, public int $b)
    {
    }
}
