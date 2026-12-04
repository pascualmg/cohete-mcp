<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

final readonly class IdInput
{
    public function __construct(public string $id)
    {
    }
}
