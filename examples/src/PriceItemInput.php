<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Schema\Format;

/** What a dashboard form is made of: a required enum, money in cents, an optional date and an optional link. */
final readonly class PriceItemInput
{
    public function __construct(
        #[Field(description: 'Slug of the bar')]
        public string $slug,
        #[Field(description: 'Name of the item, as on the menu', maxLength: 120)]
        public string $item,
        #[Field(description: 'Portion')]
        public Size $size,
        #[Field(description: 'Price in cents (12,50 in the form)', minimum: 1, format: Format::CENTS)]
        public int $price,
        #[Field(description: 'From when (default: today)', pattern: '^[0-9]{4}-[0-9]{2}-[0-9]{2}$', format: Format::DATE)]
        public ?string $from = null,
        #[Field(description: 'Where the item is shown (default: the page of the bar)', format: Format::URI)]
        public ?string $link = null,
    ) {
    }
}
