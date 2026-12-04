<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

use Cohete\UseCase\Attribute\Secret;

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
