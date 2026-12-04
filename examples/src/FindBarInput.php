<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

use Cohete\UseCase\Attribute\Field;

final readonly class FindBarInput
{
    public function __construct(
        #[Field(description: 'Slug of the bar')]
        public string $slug,
    ) {
    }
}
