<?php

declare(strict_types=1);

namespace Cohete\UseCase\Runner;

use Cohete\UseCase\Attribute\Secret;
use DateTimeInterface;
use JsonSerializable;
use ReflectionClass;
use ReflectionProperty;
use Stringable;

/**
 * Turns the result of a use case into plain data and, in the same pass, takes the `#[Secret]` values out.
 * Nothing downstream (console, MCP, HTTP, logs) ever sees them: this is the only place that does.
 */
final class ResultNormalizer
{
    /** @var array<string, string> */
    private array $secrets = [];

    /**
     * @return array{data: mixed, secrets: array<string, string>}
     */
    public static function split(mixed $result): array
    {
        $n = new self();

        return ['data' => $n->walk($result, ''), 'secrets' => $n->secrets];
    }

    /** @param class-string $class Does the result class declare secrets? */
    public static function declaresSecrets(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }
        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
            if ($p->getAttributes(Secret::class) !== []) {
                return true;
            }
        }
        $ctor = (new ReflectionClass($class))->getConstructor();
        foreach ($ctor?->getParameters() ?? [] as $p) {
            if ($p->getAttributes(Secret::class) !== []) {
                return true;
            }
        }

        return false;
    }

    private function walk(mixed $v, string $path): mixed
    {
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $item) {
                $out[$k] = $this->walk($item, $path === '' ? (string) $k : "$path.$k");
            }

            return $out;
        }
        if (!is_object($v)) {
            return $v;
        }
        if ($v instanceof \BackedEnum) {
            return $v->value;
        }
        if ($v instanceof \UnitEnum) {
            return $v->name;
        }
        if ($v instanceof DateTimeInterface) {
            return $v->format(DateTimeInterface::ATOM);
        }
        $ref = new ReflectionClass($v);
        $hasSecret = self::declaresSecrets($v::class);
        if (!$hasSecret) {
            if ($v instanceof JsonSerializable) {
                return $this->walk($v->jsonSerialize(), $path);
            }
            if ($v instanceof Stringable && $ref->getProperties(ReflectionProperty::IS_PUBLIC) === []) {
                return (string) $v;
            }
        }
        $out = [];
        foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
            $name = $p->getName();
            if (!$p->isInitialized($v)) {
                continue;
            }
            $full = $path === '' ? $name : "$path.$name";
            if ($this->isSecret($ref, $p)) {
                $raw = $p->getValue($v);
                if ($raw !== null) {
                    $this->secrets[$full] = is_scalar($raw) || $raw instanceof Stringable ? (string) $raw : '';
                }
                continue;
            }
            $out[$name] = $this->walk($p->getValue($v), $full);
        }

        return $out;
    }

    /** @param ReflectionClass<object> $ref */
    private function isSecret(ReflectionClass $ref, ReflectionProperty $p): bool
    {
        if ($p->getAttributes(Secret::class) !== []) {
            return true;
        }
        if ($p->isPromoted()) {
            foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
                if ($param->getName() === $p->getName() && $param->getAttributes(Secret::class) !== []) {
                    return true;
                }
            }
        }

        return false;
    }
}
