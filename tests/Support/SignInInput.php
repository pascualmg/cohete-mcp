<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Attribute\Secret;

/** An input with a secret, a sensitive field and a nested DTO with another sensitive field: what an audit hook must NOT see. */
final readonly class SignInInput
{
    public function __construct(
        public string $name,
        #[Field(description: 'Login email', sensitive: true)]
        public string $email,
        #[Secret]
        public ?string $password = null,
        public ?Contact $contact = null,
    ) {
    }
}
