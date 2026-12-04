<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Secret;

final readonly class Minted
{
    public function __construct(
        public string $name,
        #[Secret]
        public string $token,
    ) {
    }
}
