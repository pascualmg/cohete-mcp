<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * `Authorization: Bearer <token>` against one or more configured tokens, compared with `hash_equals`
 * (constant time, and every token is compared: no early exit that leaks which one matched).
 *
 * Refuses to be built without tokens, or with short ones: a misconfigured server fails to start instead
 * of starting open. The token is only read from the header, never from the query string (it would end up
 * in access logs).
 */
final class BearerTokenAuthenticator implements Authenticator
{
    public const MIN_LENGTH = 16;

    /** @var list<string> */
    private readonly array $tokens;

    /** @param string|list<string> $tokens */
    public function __construct(string|array $tokens)
    {
        $tokens = array_values(array_filter((array) $tokens, static fn ($t) => $t !== ''));
        if ($tokens === []) {
            throw new InvalidArgumentException('At least one non-empty bearer token is needed: an MCP server is never open by default.');
        }
        foreach ($tokens as $t) {
            if (strlen($t) < self::MIN_LENGTH) {
                throw new InvalidArgumentException('Bearer tokens need at least ' . self::MIN_LENGTH . ' characters (e.g. `openssl rand -hex 32`).');
            }
        }
        $this->tokens = $tokens;
    }

    /** Reads the token(s) from an environment variable (comma-separated for several). Throws if missing. */
    public static function fromEnv(string $variable): self
    {
        $value = getenv($variable);
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("The environment variable $variable is not set: the MCP server does not start without a token.");
        }

        return new self(array_map('trim', explode(',', $value)));
    }

    public function authenticate(ServerRequestInterface $request): bool
    {
        if (preg_match('/^Bearer\s+(\S+)$/i', $request->getHeaderLine('Authorization'), $m) !== 1) {
            return false;
        }
        $ok = false;
        foreach ($this->tokens as $token) {
            $ok = hash_equals($token, $m[1]) || $ok;
        }

        return $ok;
    }
}
