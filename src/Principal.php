<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/**
 * Who calls a use case, as the app knows them: what an `Authenticator` gives for an HTTP request, or what the app
 * resolves for the console and for MCP over stdio.
 *
 * - id: the app's own id of that person or system. null = known to be allowed but not identified (a shared token,
 *   the console run by whoever has a shell).
 * - name: for humans and logs.
 * - roles: free strings the app defines. The library does not interpret them.
 */
final readonly class Principal
{
    /** @param list<string> $roles */
    public function __construct(
        public ?string $id,
        public string $name,
        public array $roles = [],
    ) {
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /** Same identity (id and name). Roles are not compared: they may change during a session. */
    public function sameAs(?self $other): bool
    {
        return $other !== null && $other->id === $this->id && $other->name === $this->name;
    }
}
