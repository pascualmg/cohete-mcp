<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Attribute\Secret;

final readonly class MintedInput
{
    public function __construct(
        #[Field(description: 'Name of the vault entry')]
        public string $name,
        #[Secret]
        public ?string $passphrase = null,
    ) {
    }
}
