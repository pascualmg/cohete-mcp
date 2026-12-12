<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Schema\Format;

/** A result that is a key by itself (a one-time sign-in link): the caller gets it, the audit hook never does. */
final readonly class OneTimeLink
{
    public const MARKER = 'one-time-key-7f3a9c';

    public function __construct(
        #[Field(description: 'Open it once', format: Format::URI)]
        public string $url,
    ) {
    }
}
