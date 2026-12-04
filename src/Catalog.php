<?php

declare(strict_types=1);

namespace Cohete\UseCase;

use InvalidArgumentException;

/** The registered use cases, by name. */
final class Catalog
{
    /** @var array<string, Definition> */
    private array $byName = [];

    /** @param list<class-string> $handlers */
    public function __construct(array $handlers)
    {
        foreach ($handlers as $handler) {
            $def = Definition::fromHandler($handler);
            if (isset($this->byName[$def->name])) {
                throw new InvalidArgumentException("Duplicate use case name '{$def->name}'");
            }
            $this->byName[$def->name] = $def;
        }
        ksort($this->byName);
    }

    public function get(string $name): ?Definition
    {
        return $this->byName[$name] ?? null;
    }

    /** @return list<Definition> */
    public function all(): array
    {
        return array_values($this->byName);
    }

    /** Finds by MCP name (`bar_register`). */
    public function getByMcpName(string $mcpName): ?Definition
    {
        foreach ($this->byName as $def) {
            if ($def->mcpName() === $mcpName) {
                return $def;
            }
        }

        return null;
    }
}
