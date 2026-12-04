<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Field;

final readonly class FollowLogsInput
{
    public function __construct(
        #[Field(description: 'Stop by itself after this many lines (it runs until cancelled otherwise)', minimum: 1)]
        public int $max = 100000,
    ) {
    }
}
