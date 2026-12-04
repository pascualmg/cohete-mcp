<?php

declare(strict_types=1);

namespace Cohete\UseCase\Attribute;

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
 *   produces `#[Secret]` values and so a destination for them is needed.
 * - readOnly: the use case changes nothing (MCP `readOnlyHint`).
 * - console / mcp / http: which adapters may expose it. HTTP is off by default.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class UseCase
{
    /** @param class-string|null $result */
    public function __construct(
        public string $name,
        public string $description = '',
        public ?string $result = null,
        public bool $readOnly = false,
        public bool $console = true,
        public bool $mcp = true,
        public bool $http = false,
    ) {
    }
}
