<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Support;

use Psr\Container\ContainerInterface;

/** Minimal PSR-11 container for the tests: given instances, or their classes autowired by constructor type. */
final class ArrayContainer implements ContainerInterface
{
    /** @param array<string, object> $instances */
    public function __construct(private array $instances = [])
    {
    }

    public function get(string $id): mixed
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        $args = [];
        foreach ((new \ReflectionClass($id))->getConstructor()?->getParameters() ?? [] as $p) {
            $type = $p->getType();
            $args[] = $type instanceof \ReflectionNamedType && !$type->isBuiltin() ? $this->get($type->getName()) : $p->getDefaultValue();
        }

        return $this->instances[$id] = new $id(...$args);
    }

    public function has(string $id): bool
    {
        return isset($this->instances[$id]) || class_exists($id);
    }
}
