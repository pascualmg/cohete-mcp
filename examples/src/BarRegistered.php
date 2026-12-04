<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Secret;

final readonly class BarRegistered
{
    public function __construct(
        public string $slug,
        public string $plan,
        #[Secret]
        public string $password,
    ) {
    }
}
