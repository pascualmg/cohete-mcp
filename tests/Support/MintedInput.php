<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

use Cohete\UseCase\Attribute\Field;
use Cohete\UseCase\Attribute\Secret;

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
