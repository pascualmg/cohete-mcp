<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;

final readonly class Contact
{
    public function __construct(
        public string $city,
        #[Field(sensitive: true)]
        public ?string $phone = null,
    ) {
    }
}
