<?php

declare(strict_types=1);

namespace Cohete\UseCase;

use Cohete\UseCase\Attribute\UseCase;
use Cohete\UseCase\Schema\InputSpec;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;

/** A use case read from its `#[UseCase]` attribute and its handler's `__invoke`. */
final readonly class Definition
{
    /** @param class-string $handler */
    public function __construct(
        public string $name,
        public string $description,
        public string $handler,
        public InputSpec $input,
        public ?string $resultClass,
        public bool $readOnly,
        public bool $console,
        public bool $mcp,
        public bool $http,
    ) {
    }

    /** @param class-string $handler */
    public static function fromHandler(string $handler): self
    {
        $ref = new ReflectionClass($handler);
        $attr = ($ref->getAttributes(UseCase::class)[0] ?? null)?->newInstance();
        if ($attr === null) {
            throw new InvalidArgumentException("$handler has no #[UseCase] attribute");
        }
        if (preg_match('/^[a-z][a-z0-9_.:-]*$/', $attr->name) !== 1) {
            throw new InvalidArgumentException("Use case name '{$attr->name}' ($handler) must match [a-z][a-z0-9_.:-]*");
        }
        if (!$ref->hasMethod('__invoke')) {
            throw new InvalidArgumentException("$handler must be invokable (__invoke)");
        }
        $params = $ref->getMethod('__invoke')->getParameters();
        $input = InputSpec::empty();
        if ($params !== []) {
            $type = $params[0]->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || count($params) > 1) {
                throw new InvalidArgumentException("$handler::__invoke must take a single typed input DTO (or nothing)");
            }
            /** @var class-string $dto */
            $dto = $type->getName();
            $input = InputSpec::forClass($dto);
        }

        return new self($attr->name, $attr->description, $handler, $input, $attr->result, $attr->readOnly, $attr->console, $attr->mcp, $attr->http);
    }

    /** MCP tool names allow [a-zA-Z0-9_-]. */
    public function mcpName(): string
    {
        return str_replace([':', '.'], '_', $this->name);
    }
}
