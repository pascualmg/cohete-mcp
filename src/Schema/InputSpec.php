<?php

declare(strict_types=1);

namespace Cohete\Mcp\Schema;

use Cohete\Mcp\Attribute\Field;
use Cohete\Mcp\Attribute\Secret;
use Cohete\Mcp\Error\ValidationFailed;
use DateTimeInterface;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * The input DTO of a use case, described from its constructor. Generates the JSON Schema and turns a
 * raw array (decoded JSON, or console options) into the DTO, reporting every error with its field.
 *
 * Supported property types: string, int, float, bool, array (with `#[Field(items: ...)]`), backed
 * enums, DateTimeInterface and nested DTOs. `?T` or a default value makes a property optional.
 */
final class InputSpec
{
    /** @var array<class-string, self> */
    private static array $cache = [];
    /** @var array<class-string, self> */
    private static array $outputCache = [];

    /**
     * @param class-string $class
     * @param list<FieldSpec> $fields
     */
    private function __construct(public readonly string $class, public readonly array $fields, public readonly bool $output = false)
    {
    }

    /** @param class-string $class */
    public static function forClass(string $class): self
    {
        return self::$cache[$class] ??= self::read($class);
    }

    /**
     * A RESULT class, described for the output schema with the same engine: its public properties (as the
     * ResultNormalizer serializes them), without the `#[Secret]` ones, which never leave. Every property is
     * present in an output, so all of them are required. A type the input does not support becomes "any value"
     * instead of failing: the output schema describes, it does not validate.
     *
     * @param class-string $class
     */
    public static function forOutput(string $class): self
    {
        if (isset(self::$outputCache[$class])) {
            return self::$outputCache[$class];
        }
        $ref = new ReflectionClass($class);
        $promoted = [];
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            $promoted[$param->getName()] = $param;
        }
        $fields = [];
        foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic()) {
                continue;
            }
            $param = $prop->isPromoted() ? ($promoted[$prop->getName()] ?? null) : null;
            if ($prop->getAttributes(Secret::class) !== [] || ($param?->getAttributes(Secret::class) ?? []) !== []) {
                continue;
            }
            try {
                $fields[] = self::readField($class, $prop, true);
            } catch (LogicException) {
                $fields[] = new FieldSpec(name: $prop->getName(), type: 'mixed', nullable: false, required: true, hasDefault: false, default: null, description: '', secret: false);
            }
        }

        return self::$outputCache[$class] = new self($class, $fields, true);
    }

    /** A use case without arguments. */
    public static function empty(): self
    {
        return new self(\stdClass::class, []);
    }

    /** @param class-string $class */
    private static function read(string $class): self
    {
        $ctor = (new ReflectionClass($class))->getConstructor();
        $fields = [];
        foreach ($ctor?->getParameters() ?? [] as $p) {
            $fields[] = self::readField($class, $p);
        }

        return new self($class, $fields);
    }

    /** @param class-string $class */
    private static function readField(string $class, ReflectionParameter|\ReflectionProperty $p, bool $output = false): FieldSpec
    {
        $type = $p->getType();
        if ($type !== null && !$type instanceof ReflectionNamedType) {
            if ($type instanceof \ReflectionUnionType) {
                $named = array_values(array_filter($type->getTypes(), static fn ($t) => !($t instanceof ReflectionNamedType && $t->getName() === 'null')));
                if (count($named) === 1 && $named[0] instanceof ReflectionNamedType) {
                    $type = $named[0];
                }
            }
            if (!$type instanceof ReflectionNamedType) {
                throw new LogicException("$class::\${$p->getName()}: union and intersection types are not supported in a use case input");
            }
            $nullable = true;
        } else {
            $nullable = $type === null || $type->allowsNull();
        }
        $typeName = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
        $field = ($p->getAttributes(Field::class)[0] ?? null)?->newInstance() ?? new Field();
        $secret = $p->getAttributes(Secret::class) !== [];

        $json = 'mixed';
        $enumValues = $enumClass = $nested = $itemsType = $dateClass = null;
        if ($type instanceof ReflectionNamedType) {
            if ($typeName === 'mixed') {
                $json = 'mixed';
            } elseif ($type->isBuiltin()) {
                $json = match ($typeName) {
                    'string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean', 'array' => 'array',
                    default => throw new LogicException("$class::\${$p->getName()}: type $typeName is not supported in a use case input"),
                };
            } elseif ($output && enum_exists($typeName) && !is_subclass_of($typeName, \BackedEnum::class)) {
                $enumValues = array_map(static fn (\UnitEnum $c) => $c->name, $typeName::cases()); // the normalizer gives the name
                $json = 'string';
            } elseif (enum_exists($typeName)) {
                if (!is_subclass_of($typeName, \BackedEnum::class)) {
                    throw new LogicException("$class::\${$p->getName()}: only backed enums are supported");
                }
                $enumClass = $typeName;
                $enumValues = array_map(static fn (\BackedEnum $c) => $c->value, $typeName::cases());
                $json = is_int($enumValues[0] ?? null) ? 'integer' : 'string';
            } elseif (is_a($typeName, DateTimeInterface::class, true)) {
                $json = 'string';
                $dateClass = $typeName;
            } else {
                $json = 'object';
                $nested = $typeName;
            }
        }
        if ($json === 'array' && $field->items !== null) {
            $itemsType = match ($field->items) {
                'string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean',
                default => 'object',
            };
            $nested = $itemsType === 'object' ? $field->items : null;
        }

        $hasDefault = !$output && $p instanceof ReflectionParameter && $p->isDefaultValueAvailable();

        return new FieldSpec(
            name: $p->getName(),
            type: $json,
            nullable: $nullable && $typeName !== 'mixed',
            required: $output || (!$hasDefault && !$nullable),
            hasDefault: $hasDefault,
            default: $hasDefault ? $p->getDefaultValue() : null,
            description: $field->description,
            secret: $secret,
            enumValues: $enumValues,
            enumClass: $enumClass,
            nestedClass: $nested,
            itemsType: $itemsType,
            dateClass: $dateClass,
            minLength: $field->minLength,
            maxLength: $field->maxLength,
            minimum: $field->minimum,
            maximum: $field->maximum,
            pattern: $field->pattern,
            example: $field->example,
            format: $field->format,
            output: $output,
            sensitive: $field->sensitive,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSchema(): array
    {
        $props = [];
        $required = [];
        foreach ($this->fields as $f) {
            $props[$f->name] = $f->jsonSchema();
            if ($f->required) {
                $required[] = $f->name;
            }
        }
        $schema = ['type' => 'object', 'properties' => (object) $props, 'additionalProperties' => false];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * The raw input as it can be told to a log or an audit hook: ONLY the declared fields that are neither `#[Secret]`
     * nor `#[Field(sensitive: true)]`, nested DTOs (and lists of them) filtered the same way. Unknown keys are dropped:
     * a mistyped `pasword` carries the password all the same. Values are as given (the input may be invalid).
     *
     * @param array<mixed> $input
     * @return array<string, mixed>
     */
    public function sanitize(array $input): array
    {
        $clean = [];
        foreach ($this->fields as $f) {
            if ($f->hidden() || !array_key_exists($f->name, $input)) {
                continue;
            }
            $value = $input[$f->name];
            if ($f->nestedClass !== null && is_array($value)) {
                $nested = self::forClass($f->nestedClass);
                $value = $f->type === 'array'
                    ? array_map(static fn (mixed $item): mixed => is_array($item) ? $nested->sanitize($item) : null, $value)
                    : $nested->sanitize($value);
            }
            $clean[$f->name] = $value;
        }

        return $clean;
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    public function field(string $name): ?FieldSpec
    {
        foreach ($this->fields as $f) {
            if ($f->name === $name) {
                return $f;
            }
        }

        return null;
    }

    /**
     * Validates and builds the DTO.
     *
     * @param array<mixed> $input
     * @throws ValidationFailed with every error, keyed by field (`address.street`, `tags.0`)
     */
    public function map(array $input): object
    {
        $errors = [];
        $args = $this->collect($input, '', $errors);
        if ($errors !== []) {
            throw new ValidationFailed('The input is not valid', $errors);
        }
        try {
            return $this->class === \stdClass::class ? new \stdClass() : new ($this->class)(...$args);
        } catch (ValidationFailed $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            throw new ValidationFailed($e->getMessage(), []);
        } catch (Throwable $e) {
            throw new ValidationFailed('The input is not valid', []);
        }
    }

    /**
     * @param array<mixed> $input
     * @param array<string, string> $errors
     * @return array<string, mixed>
     */
    private function collect(array $input, string $prefix, array &$errors): array
    {
        $known = array_map(static fn (FieldSpec $f) => $f->name, $this->fields);
        foreach (array_keys($input) as $key) {
            if (!in_array((string) $key, $known, true)) {
                $errors[$prefix . $key] = 'Unknown field';
            }
        }
        $args = [];
        foreach ($this->fields as $f) {
            $path = $prefix . $f->name;
            if (!array_key_exists($f->name, $input)) {
                if ($f->required) {
                    $errors[$path] = 'Required';
                }
                continue;
            }
            $value = $input[$f->name];
            if ($value === null) {
                if ($f->nullable) {
                    $args[$f->name] = null;
                } else {
                    $errors[$path] = 'Cannot be null';
                }
                continue;
            }
            $before = count($errors);
            $converted = $this->convert($f, $value, $path, $errors);
            if (count($errors) === $before) {
                $args[$f->name] = $converted;
            }
        }

        return $args;
    }

    /** @param array<string, string> $errors */
    private function convert(FieldSpec $f, mixed $v, string $path, array &$errors): mixed
    {
        $shown = static fn (): string => $f->hidden() ? '' : ' (got ' . self::describe($v) . ')';
        switch ($f->type) {
            case 'mixed':
                return $v;
            case 'string':
                if (!is_string($v)) {
                    $errors[$path] = 'Must be a string' . $shown();
                    return null;
                }
                $len = mb_strlen($v);
                if ($f->minLength !== null && $len < $f->minLength) {
                    $errors[$path] = "At least {$f->minLength} characters";
                } elseif ($f->maxLength !== null && $len > $f->maxLength) {
                    $errors[$path] = "At most {$f->maxLength} characters";
                } elseif ($f->pattern !== null && @preg_match('~' . str_replace('~', '\~', $f->pattern) . '~u', $v) !== 1) {
                    $errors[$path] = 'Does not match the expected format';
                } elseif ($f->enumClass !== null) {
                    return $this->toEnum($f, $v, $path, $errors);
                } elseif ($f->dateClass !== null) {
                    try {
                        return new ($f->dateClass === DateTimeInterface::class ? \DateTimeImmutable::class : $f->dateClass)($v);
                    } catch (Throwable) {
                        $errors[$path] = 'Must be a date-time (ISO 8601)';
                    }
                }
                return $v;
            case 'integer':
                if (!is_int($v)) {
                    $errors[$path] = 'Must be an integer' . $shown();
                    return null;
                }
                if ($f->enumClass !== null) {
                    return $this->toEnum($f, $v, $path, $errors);
                }
                return $this->range($f, $v, $path, $errors);
            case 'number':
                if (!is_int($v) && !is_float($v)) {
                    $errors[$path] = 'Must be a number' . $shown();
                    return null;
                }
                return $this->range($f, (float) $v, $path, $errors);
            case 'boolean':
                if (!is_bool($v)) {
                    $errors[$path] = 'Must be true or false' . $shown();
                    return null;
                }
                return $v;
            case 'array':
                if (!is_array($v) || !array_is_list($v)) {
                    $errors[$path] = 'Must be a list' . $shown();
                    return null;
                }
                $out = [];
                foreach ($v as $i => $item) {
                    $out[] = $this->convertItem($f, $item, "$path.$i", $errors);
                }
                return $out;
            case 'object':
                if (!is_array($v) || ($v !== [] && array_is_list($v))) {
                    $errors[$path] = 'Must be an object' . $shown();
                    return null;
                }
                /** @var class-string $cls */
                $cls = $f->nestedClass;
                $inner = InputSpec::forClass($cls);
                $args = $inner->collect($v, "$path.", $errors);
                if (array_filter($errors, static fn ($k) => str_starts_with((string) $k, "$path."), ARRAY_FILTER_USE_KEY) !== []) {
                    return null;
                }
                try {
                    return new $cls(...$args);
                } catch (\InvalidArgumentException $e) {
                    $errors[$path] = $e->getMessage();
                    return null;
                }
        }

        return $v;
    }

    /** @param array<string, string> $errors */
    private function convertItem(FieldSpec $f, mixed $item, string $path, array &$errors): mixed
    {
        $itemSpec = new FieldSpec(
            name: $f->name, type: $f->itemsType ?? 'mixed', nullable: false, required: true, hasDefault: false, default: null,
            description: '', secret: $f->secret, nestedClass: $f->nestedClass, sensitive: $f->sensitive,
        );

        return $this->convert($itemSpec, $item, $path, $errors);
    }

    /** @param array<string, string> $errors */
    private function toEnum(FieldSpec $f, string|int $v, string $path, array &$errors): mixed
    {
        /** @var class-string<\BackedEnum> $enum */
        $enum = $f->enumClass;
        $case = $enum::tryFrom($v);
        if ($case === null) {
            $errors[$path] = 'Must be one of: ' . implode(', ', array_map('strval', $f->enumValues ?? []));
        }

        return $case;
    }

    /** @param array<string, string> $errors */
    private function range(FieldSpec $f, int|float $v, string $path, array &$errors): int|float
    {
        if ($f->minimum !== null && $v < $f->minimum) {
            $errors[$path] = "Minimum {$f->minimum}";
        } elseif ($f->maximum !== null && $v > $f->maximum) {
            $errors[$path] = "Maximum {$f->maximum}";
        }

        return $v;
    }

    private static function describe(mixed $v): string
    {
        return get_debug_type($v);
    }
}
