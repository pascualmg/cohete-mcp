<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Schema\Format;

final readonly class BarUnpublished
{
    public function __construct(
        public string $slug,
        #[Field(description: 'The address that no longer answers', format: Format::URI)]
        public string $url,
        public \DateTimeImmutable $unpublishedAt,
        #[Field(description: 'Who did it; null if nobody was identified')]
        public ?string $by,
    ) {
    }
}
