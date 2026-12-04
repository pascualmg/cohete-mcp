<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;

final readonly class Address
{
    public function __construct(
        #[Field(description: 'Street and number')]
        public string $street,
        public ?string $city = null,
    ) {
    }
}
