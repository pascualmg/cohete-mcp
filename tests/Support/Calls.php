<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

/** Counts how many times a handler really ran. */
final class Calls
{
    public int $count = 0;
}
