<?php

declare(strict_types=1);

namespace Cohete\UseCase\Runner;

use Cohete\UseCase\Definition;

/**
 * Decides where the secrets of a use case go: given the use case and its raw input, a path (or null:
 * none configured). Wrap a closure: `new SecretsDestination(fn (Definition $d, array $in) => "$dir/{$in['slug']}.txt")`.
 */
final readonly class SecretsDestination
{
    /** @param \Closure(Definition, array<mixed>): ?string $resolve */
    public function __construct(private \Closure $resolve)
    {
    }

    /** A new file per run under `$dir`: `$dir/bar_register-20261204-101500-a1b2c3d4.txt`. Never collides. */
    public static function inDirectory(string $dir): self
    {
        return new self(static fn (Definition $d): string => sprintf(
            '%s/%s-%s-%s.txt',
            rtrim($dir, '/'),
            $d->mcpName(),
            date('Ymd-His'),
            bin2hex(random_bytes(4)),
        ));
    }

    /** @param array<mixed> $input */
    public function pathFor(Definition $definition, array $input): ?string
    {
        return ($this->resolve)($definition, $input);
    }
}
