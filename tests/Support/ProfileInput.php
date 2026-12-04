<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

use Cohete\UseCase\Attribute\Field;

final readonly class ProfileInput
{
    /** @param list<string> $tags */
    public function __construct(
        #[Field(description: 'Full name', minLength: 2, maxLength: 10)]
        public string $name,
        #[Field(description: 'Age in years', minimum: 18, maximum: 120)]
        public int $age,
        public Level $level = Level::Low,
        public bool $active = true,
        public ?Address $address = null,
        #[Field(items: 'string')]
        public array $tags = [],
        public ?float $score = null,
    ) {
    }
}
