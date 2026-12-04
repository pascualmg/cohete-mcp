<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

use Cohete\UseCase\Attribute\Secret;

final readonly class Minted
{
    public function __construct(
        public string $name,
        #[Secret]
        public string $token,
    ) {
    }
}
