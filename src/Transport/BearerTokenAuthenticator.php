<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * `Authorization: Bearer <token>` against one or more configured tokens, compared with `hash_equals`
 * (constant time, and every token is compared: no early exit that leaks which one matched).
 *
 * Each token can identify someone: `new BearerTokenAuthenticator([$adaToken => new Principal('op-1', 'Ada')])`.
 * A token given without a Principal (`new BearerTokenAuthenticator($token)`, a list, `fromEnv()`) gives the
 * principal passed as `$anonymous`, by default one without id named "bearer": allowed, not identified.
 *
 * Refuses to be built without tokens, with short ones or with the same token twice: a misconfigured server fails to start instead
 * of starting open. The token is only read from the header, never from the query string (it would end up
 * in access logs).
 */
final class BearerTokenAuthenticator implements Authenticator
{
    public const MIN_LENGTH = 16;

    /** @var list<array{string, Principal}> */
    private readonly array $tokens;

    /** @param string|array<int|string, string|Principal> $tokens a token, a list of tokens, or token => Principal */
    public function __construct(string|array $tokens, ?Principal $anonymous = null)
    {
        $anonymous ??= new Principal(null, 'bearer');
        $pairs = [];
        foreach ((array) $tokens as $key => $value) {
            [$token, $principal] = $value instanceof Principal ? [(string) $key, $value] : [$value, $anonymous];
            if ($token === '') {
                continue;
            }
            if (strlen($token) < self::MIN_LENGTH) {
                throw new InvalidArgumentException('Bearer tokens need at least ' . self::MIN_LENGTH . ' characters (e.g. `openssl rand -hex 32`).');
            }
            foreach ($pairs as [$seen]) {
                if (hash_equals($seen, $token)) {
                    // One token, one principal: who the caller is must never depend on the order of the list.
                    throw new InvalidArgumentException('Duplicate bearer token');
                }
            }
            $pairs[] = [$token, $principal];
        }
        if ($pairs === []) {
            throw new InvalidArgumentException('At least one non-empty bearer token is needed: an MCP server is never open by default.');
        }
        $this->tokens = $pairs;
    }

    /** Reads the token(s) from an environment variable (comma-separated for several). Throws if missing. */
    public static function fromEnv(string $variable, ?Principal $as = null): self
    {
        $value = getenv($variable);
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("The environment variable $variable is not set: the MCP server does not start without a token.");
        }

        return new self(array_map('trim', explode(',', $value)), $as);
    }

    public function authenticate(ServerRequestInterface $request): ?Principal
    {
        if (preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m) !== 1) {
            return null;
        }
        $found = null;
        foreach ($this->tokens as [$token, $principal]) {
            if (hash_equals($token, $m[1])) {
                $found ??= $principal;
            }
        }

        return $found;
    }
}
