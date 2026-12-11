<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use Psr\Http\Message\ServerRequestInterface;
use React\Promise\PromiseInterface;

/**
 * Decides whether an HTTP request may use the endpoints of the library (MCP, `GET /commands`, `POST /commands/{name}`),
 * and WHO makes it: the Principal reaches the use case in its Invocation. null = refused (401).
 *
 * It may answer at once (`?Principal`) or with a promise of one, when knowing who it is takes I/O: a session cookie
 * looked up in a database, a token introspected over HTTP. A promise that rejects is a refusal too (401).
 *
 * There is no "open" implementation on purpose: not authenticating has to be a conscious act of writing your own.
 * `BearerTokenAuthenticator` comes with the library; a session cookie is the app's (it knows its cookie, its sessions
 * and its CSRF token: see `examples/src/SessionCookieAuthenticator.php`). `FirstOfAuthenticator` combines several.
 */
interface Authenticator
{
    /** @return Principal|PromiseInterface<?Principal>|null */
    public function authenticate(ServerRequestInterface $request): Principal|PromiseInterface|null;
}
