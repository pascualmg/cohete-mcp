<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use InvalidArgumentException;
use Psr\Http\Message\ServerRequestInterface;
use React\Promise\PromiseInterface;

/**
 * Several ways in, one Principal: asks each Authenticator in order and takes the first that recognizes the request.
 * E.g. a Bearer per operator for MCP clients, then the operator's session cookie for the dashboard:
 *
 *     new FirstOfAuthenticator(new BearerTokenAuthenticator([...]), new MySessionCookieAuthenticator(...))
 *
 * Synchronous authenticators keep answering synchronously; the first asynchronous one turns the answer into a promise.
 * Each one must refuse (null) what is not its own: the order decides only between two that would both accept.
 */
final class FirstOfAuthenticator implements Authenticator
{
    /** @var list<Authenticator> */
    private readonly array $authenticators;

    public function __construct(Authenticator ...$authenticators)
    {
        if ($authenticators === []) {
            throw new InvalidArgumentException('FirstOfAuthenticator needs at least one Authenticator');
        }
        $this->authenticators = array_values($authenticators);
    }

    public function authenticate(ServerRequestInterface $request): Principal|PromiseInterface|null
    {
        return $this->from(0, $request);
    }

    /** @return Principal|PromiseInterface<?Principal>|null */
    private function from(int $i, ServerRequestInterface $request): Principal|PromiseInterface|null
    {
        $authenticator = $this->authenticators[$i] ?? null;
        if ($authenticator === null) {
            return null;
        }
        $answer = $authenticator->authenticate($request);
        if ($answer instanceof PromiseInterface) {
            return $answer->then(fn (?Principal $p): Principal|PromiseInterface|null => $p ?? $this->from($i + 1, $request));
        }

        return $answer ?? $this->from($i + 1, $request);
    }
}
