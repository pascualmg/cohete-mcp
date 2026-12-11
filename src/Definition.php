<?php

declare(strict_types=1);

namespace Cohete\Mcp;

use Cohete\Mcp\Attribute\UseCase;
use Cohete\Mcp\Runner\ResultNormalizer;
use Cohete\Mcp\Schema\InputSpec;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;

/** A use case read from its `#[UseCase]` attribute and its handler's `__invoke`. */
final readonly class Definition
{
    /** The input key that carries the confirmation of a destructive use case, in every channel. */
    public const CONFIRM = 'confirm';

    /**
     * @param class-string $handler
     * @param array<string, mixed>|null $outputSchema JSON Schema of the result, from the `result` class
     * @param bool $takesInput `__invoke` takes the input DTO (first argument)
     * @param bool $takesInvocation `__invoke` takes the Invocation (last argument)
     * @param list<string> $roles who may see and run it: any of these roles; empty = anyone the channel lets in
     */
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
        public bool $destructive = false,
        public ?string $confirm = null,
        public bool $idempotent = false,
        public ?string $group = null,
        public ?array $outputSchema = null,
        public bool $takesInput = false,
        public bool $takesInvocation = false,
        public array $roles = [],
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

        $input = InputSpec::empty();
        $takesInput = $takesInvocation = false;
        $params = $ref->getMethod('__invoke')->getParameters();
        foreach ($params as $i => $param) {
            $type = $param->getType();
            $class = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
            if ($class === Invocation::class && $i === count($params) - 1) {
                $takesInvocation = true;
            } elseif ($class !== null && $class !== Invocation::class && $i === 0) {
                $takesInput = true;
                /** @var class-string $class */
                $input = InputSpec::forClass($class);
            } else {
                throw new InvalidArgumentException("$handler::__invoke must take a typed input DTO and/or, last, an Invocation (or nothing)");
            }
        }

        self::checkConfirmation($handler, $attr, $input);
        foreach ($attr->roles as $role) {
            if (trim($role) === '') {
                throw new InvalidArgumentException("$handler: `roles` must be a list of non-empty strings");
            }
        }

        return new self(
            $attr->name, $attr->description, $handler, $input, $attr->result, $attr->readOnly, $attr->console, $attr->mcp, $attr->http,
            $attr->destructive, $attr->confirm, $attr->idempotent, $attr->group, self::outputSchemaOf($attr->result), $takesInput, $takesInvocation,
            $attr->roles,
        );
    }

    /**
     * May this principal see and run it? Without `roles`, anyone the channel let in. With them, a principal with at
     * least one; a null principal has none.
     */
    public function allows(?Principal $principal): bool
    {
        if ($this->roles === []) {
            return true;
        }
        foreach ($this->roles as $role) {
            if ($principal?->hasRole($role)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What a UI needs to show it and build its form: the entry of `GET /commands`.
     *
     * - confirm: null if it is not destructive. Otherwise `field` (the input field whose value is typed again) or,
     *   without one, `value` (the use case name), and `hint` for humans.
     * - input / output: JSON Schemas. `output` is null without a describable `result` class.
     *
     * @return array{name: string, description: string, group: ?string, readOnly: bool, destructive: bool, idempotent: bool, confirm: ?array{field: ?string, value?: string, hint: string}, input: array<string, mixed>, output: ?array<string, mixed>}
     */
    public function describe(): array
    {
        $confirm = null;
        if ($this->destructive) {
            $confirm = $this->confirm !== null
                ? ['field' => $this->confirm, 'hint' => $this->confirmationHint()]
                : ['field' => null, 'value' => $this->name, 'hint' => $this->confirmationHint()];
        }

        return [
            'name' => $this->name,
            'description' => $this->description,
            'group' => $this->group,
            'readOnly' => $this->readOnly,
            'destructive' => $this->destructive,
            'idempotent' => $this->idempotent,
            'confirm' => $confirm,
            'input' => $this->inputSchema(),
            'output' => $this->outputSchema,
        ];
    }

    /** MCP tool names allow [a-zA-Z0-9_-]. */
    public function mcpName(): string
    {
        return str_replace([':', '.'], '_', $this->name);
    }

    /**
     * The JSON Schema of the input as the clients see it: the DTO's, plus the required `confirm` of a destructive
     * use case.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        $schema = $this->input->jsonSchema();
        if (!$this->destructive) {
            return $schema;
        }
        $schema['properties'] = (object) [...(array) $schema['properties'], self::CONFIRM => ['type' => 'string', 'description' => $this->confirmationHint()]];
        $schema['required'] = [...($schema['required'] ?? []), self::CONFIRM];

        return $schema;
    }

    /** What has to be typed to confirm, for humans: "the value of `slug`" or "the name of the use case". */
    public function confirmationHint(): string
    {
        return $this->confirm !== null
            ? "Destructive: type the value of `{$this->confirm}` again to confirm"
            : "Destructive: type `{$this->name}` to confirm";
    }

    /** @param class-string $handler */
    private static function checkConfirmation(string $handler, UseCase $attr, InputSpec $input): void
    {
        if ($attr->confirm !== null && !$attr->destructive) {
            throw new InvalidArgumentException("$handler: `confirm` only makes sense with `destructive: true`");
        }
        if ($attr->readOnly && $attr->destructive) {
            throw new InvalidArgumentException("$handler: a use case cannot be readOnly and destructive");
        }
        if (!$attr->destructive) {
            return;
        }
        if ($input->field(self::CONFIRM) !== null) {
            throw new InvalidArgumentException("$handler: the input field `" . self::CONFIRM . '` is reserved for the confirmation of a destructive use case');
        }
        if ($attr->confirm === null) {
            return;
        }
        $field = $input->field($attr->confirm);
        if ($field === null || $field->secret || !in_array($field->type, ['string', 'integer'], true) || !$field->required) {
            throw new InvalidArgumentException("$handler: `confirm: '{$attr->confirm}'` must name a required, non-secret string or integer field of the input");
        }
    }

    /**
     * @param class-string|null $result
     * @return array<string, mixed>|null
     */
    private static function outputSchemaOf(?string $result): ?array
    {
        if ($result === null || !class_exists($result)) {
            return null;
        }
        $secrets = ResultNormalizer::declaresSecrets($result);
        $ref = new ReflectionClass($result);
        // Serialized by their own hand (jsonSerialize, __toString): the properties say nothing about the shape.
        if (!$secrets && ($ref->implementsInterface(\JsonSerializable::class) || ($ref->implementsInterface(\Stringable::class) && $ref->getProperties(\ReflectionProperty::IS_PUBLIC) === []))) {
            return null;
        }
        $schema = InputSpec::forOutput($result)->jsonSchema();
        if ($secrets) {
            $schema['properties'] = (object) [...(array) $schema['properties'], 'secrets_file' => ['type' => 'string', 'description' => 'Where the secrets of the result were written (0600). They never travel']];
            $schema['required'] = [...($schema['required'] ?? []), 'secrets_file'];
        }

        return $schema;
    }
}
