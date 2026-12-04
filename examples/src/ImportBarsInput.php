<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Field;

final readonly class ImportBarsInput
{
    public function __construct(
        #[Field(description: 'How many bars to import', minimum: 1, maximum: 100)]
        public int $items = 3,
        #[Field(description: 'Make the import fail when it reaches this item (to see an error in the middle of the stream)', minimum: 1)]
        public ?int $failAt = null,
    ) {
    }
}
