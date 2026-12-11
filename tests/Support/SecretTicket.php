<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Support;

use Cohete\Mcp\Attribute\Secret;

/** A result with a secret: the secret is not in the output schema, `secrets_file` is. */
final readonly class SecretTicket
{
    public function __construct(
        public string $id,
        #[Secret]
        public string $code,
    ) {
    }
}
