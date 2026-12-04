<?php

declare(strict_types=1);

namespace Cohete\UseCase\Mcp;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides whether an HTTP request may use the MCP endpoints (and the optional use case endpoint).
 * There is no "open" implementation on purpose: not authenticating has to be a conscious act of
 * writing your own.
 */
interface Authenticator
{
    public function authenticate(ServerRequestInterface $request): bool;
}
