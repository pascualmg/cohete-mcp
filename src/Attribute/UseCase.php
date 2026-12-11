<?php

declare(strict_types=1);

namespace Cohete\Mcp\Attribute;

use Attribute;

/**
 * Declares a use case. Goes on an invokable handler class whose `__invoke(InputDto $input)`
 * returns a `PromiseInterface` (or a plain value) with the result.
 *
 *     #[UseCase(name: 'bar:register', description: 'Registers a bar', result: BarRegistered::class)]
 *     final class RegisterBar { public function __invoke(RegisterBarInput $in): PromiseInterface {...} }
 *
 * - name: console command name. The MCP tool name is the same with `:` and `.` replaced by `_`.
 * - result: optional result class. Lets the adapters know BEFORE running the use case that it
 *   produces `#[Secret]` values and so a destination for them is needed, and gives the output schema
 *   (MCP `outputSchema`).
 * - readOnly: the use case changes nothing (MCP `readOnlyHint`).
 * - destructive: it destroys or undoes something that cannot simply be redone (MCP `destructiveHint`). It must
 *   be CONFIRMED: the input carries `confirm`, equal to the value of the field named by `confirm:` (or, without
 *   it, to the use case name). The runner checks it, so every channel demands it.
 * - confirm: the input field whose value has to be typed again to confirm (`confirm: 'slug'`). Only with `destructive`.
 * - idempotent: calling it twice with the same input does nothing more (MCP `idempotentHint`).
 * - group: the section a UI (a dashboard) shows it under. Plain text.
 * - roles: who may see it and run it. Empty (the default): anyone the channel lets in. Otherwise the caller's
 *   Principal must have AT LEAST ONE of these roles, in EVERY channel (the runner checks it): without one it does not
 *   appear in the catalog, in `tools/list`, and running it answers as if it did not exist. A null principal (the
 *   console or stdio when the app says nobody) has no roles: give the console a Principal with roles to run them.
 * - console / mcp / http: which adapters may expose it. Exposing to the network is OPT-IN: `mcp` and `http`
 *   are off unless written here.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class UseCase
{
    /**
     * @param class-string|null $result
     * @param list<string> $roles
     */
    public function __construct(
        public string $name,
        public string $description = '',
        public ?string $result = null,
        public bool $readOnly = false,
        public bool $console = true,
        public bool $mcp = false,
        public bool $http = false,
        public bool $destructive = false,
        public ?string $confirm = null,
        public bool $idempotent = false,
        public ?string $group = null,
        public array $roles = [],
    ) {
    }
}
