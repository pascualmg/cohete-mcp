<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Schema\Format;

final readonly class ItemPriced
{
    public function __construct(
        public string $message,
        public string $item,
        #[Field(format: Format::CENTS)]
        public int $price,
        #[Field(description: 'Where it is shown', format: Format::URI)]
        public string $page,
        public \DateTimeImmutable $pricedAt,
    ) {
    }
}
