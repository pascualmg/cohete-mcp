<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Decides whether an HTTP request may use the MCP endpoints (and the optional use case endpoint), and WHO makes
 * it: the Principal reaches the use case in its Invocation. null = refused (401).
 *
 * There is no "open" implementation on purpose: not authenticating has to be a conscious act of writing your own.
 * A session cookie, OIDC, per-client tokens... are one class implementing this method.
 */
interface Authenticator
{
    public function authenticate(ServerRequestInterface $request): ?Principal;
}
