<?php

declare(strict_types=1);

namespace Cohete\UseCase\Examples;

use Cohete\UseCase\Attribute\Field;

/** The input DTO: the JSON Schema, the console options and the validation all come from here. */
final readonly class RegisterBarInput
{
    /** @param list<string> $tags */
    public function __construct(
        #[Field(description: 'URL slug, unique', minLength: 3, maxLength: 40, pattern: '^[a-z0-9-]+$')]
        public string $slug,
        #[Field(description: 'Name of the bar', maxLength: 120)]
        public string $name,
        #[Field(description: 'Plan to start with')]
        public Plan $plan = Plan::Free,
        #[Field(description: 'Free-form labels', items: 'string')]
        public array $tags = [],
    ) {
    }
}
