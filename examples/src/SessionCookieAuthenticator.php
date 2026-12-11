<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Principal;
use Cohete\Mcp\Transport\Authenticator;
use Psr\Http\Message\ServerRequestInterface;
use React\Promise\PromiseInterface;

/**
 * EXAMPLE, not part of the library: how an app plugs ITS session cookie in. The library does not know your cookie,
 * your session store or your login: it gives you the request and wants a Principal (or a promise of one) back.
 *
 * What any cookie authenticator must do, because a browser sends the cookie on its own:
 * - Read only its own cookie (`__Host-` prefixed in production: Secure, Path=/, no Domain).
 * - Look the session up (here a Closure returning a promise: your database).
 * - For anything that writes (POST, DELETE...) demand the exact `Origin` of the dashboard AND a CSRF token tied to the
 *   session in a header (`X-CSRF-Token`): a custom header cannot be sent cross-site without a CORS preflight, and the
 *   token cannot be guessed. Reads (`GET /commands`) need the cookie only: a cross-site page cannot read the answer.
 * - Anything wrong: null (401). Never throw for "not mine": the next authenticator in a FirstOfAuthenticator may know it.
 *
 * Also set `McpHttpOptions(allowedOrigins: ['https://your-panel'])`: the library refuses any other `Origin` with 403.
 */
final class SessionCookieAuthenticator implements Authenticator
{
    private const SAFE = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * @param \Closure(string): PromiseInterface<array{principal: Principal, csrf: string}|null> $sessions session id => the
     *        session's principal and CSRF token, or null if there is no such live session
     */
    public function __construct(
        private readonly string $cookieName,
        private readonly \Closure $sessions,
        private readonly string $origin,
    ) {
    }

    public function authenticate(ServerRequestInterface $request): Principal|PromiseInterface|null
    {
        $sessionId = $request->getCookieParams()[$this->cookieName] ?? self::cookieFromHeader($request, $this->cookieName);
        if (!is_string($sessionId) || $sessionId === '') {
            return null;
        }
        $writes = !in_array(strtoupper($request->getMethod()), self::SAFE, true);
        if ($writes && $request->getHeaderLine('Origin') !== $this->origin) {
            return null;
        }
        $csrf = $request->getHeaderLine('X-CSRF-Token');

        return ($this->sessions)($sessionId)->then(
            static fn (?array $session): ?Principal => $session === null || ($writes && !hash_equals($session['csrf'], $csrf))
                ? null
                : $session['principal'],
        );
    }

    /** Requests built by hand (tests) carry the cookie only in the header; Cohete's server also fills getCookieParams(). */
    private static function cookieFromHeader(ServerRequestInterface $request, string $name): ?string
    {
        foreach (explode(';', $request->getHeaderLine('Cookie')) as $pair) {
            [$key, $value] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
            if ($key === $name) {
                return urldecode($value);
            }
        }

        return null;
    }
}
