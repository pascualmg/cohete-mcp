<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Schema\Format;

final readonly class Ticket
{
    /** @param list<Address> $addresses */
    public function __construct(
        public string $id,
        #[Field(description: 'Where to see it', format: Format::URI)]
        public string $link,
        public \DateTimeImmutable $issuedAt,
        #[Field(format: Format::CENTS)]
        public int $amount,
        public ?string $note,
        public Level $level,
        #[Field(items: Address::class)]
        public array $addresses,
    ) {
    }
}
