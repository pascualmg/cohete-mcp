<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;

/** A network transport that knows who opened each session: the use cases called in it get that Principal. */
interface KnowsPrincipals
{
    public function principalOf(string $sessionId): ?Principal;
}
