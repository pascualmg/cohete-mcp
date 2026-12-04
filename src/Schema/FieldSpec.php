<?php

declare(strict_types=1);

namespace Cohete\UseCase\Schema;

/**
 * One input property, read once from the DTO constructor. It is the single source of truth: the
 * JSON Schema, the console options, the coercion and the validation all come from here.
 */
final readonly class FieldSpec
{
    /**
     * @param 'string'|'integer'|'number'|'boolean'|'array'|'object'|'mixed' $type JSON Schema type
     * @param list<string|int>|null $enumValues
     * @param class-string|null $enumClass
     * @param class-string|null $nestedClass DTO of an `object` property, or of the elements of an `array`
     * @param 'string'|'integer'|'number'|'boolean'|'object'|null $itemsType type of the elements of an `array`
     * @param class-string|null $dateClass property typed as DateTimeInterface
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public bool $required,
        public bool $hasDefault,
        public mixed $default,
        public string $description,
        public bool $secret,
        public ?array $enumValues = null,
        public ?string $enumClass = null,
        public ?string $nestedClass = null,
        public ?string $itemsType = null,
        public ?string $dateClass = null,
        public ?int $minLength = null,
        public ?int $maxLength = null,
        public int|float|null $minimum = null,
        public int|float|null $maximum = null,
        public ?string $pattern = null,
        public mixed $example = null,
    ) {
    }

    /** `bar_slug` and `barSlug` both give `--bar-slug`. */
    public function optionName(): string
    {
        $snake = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', '_$1', $this->name));

        return str_replace('_', '-', $snake);
    }

    /** @return array<string, mixed> */
    public function jsonSchema(): array
    {
        $s = [];
        if ($this->type !== 'mixed') {
            $s['type'] = $this->nullable ? [$this->type, 'null'] : $this->type;
        }
        if ($this->description !== '') {
            $s['description'] = $this->description;
        }
        if ($this->dateClass !== null) {
            $s['format'] = 'date-time';
        }
        if ($this->enumValues !== null) {
            $s['enum'] = $this->nullable ? [...$this->enumValues, null] : $this->enumValues;
        }
        foreach (['minLength', 'maxLength', 'minimum', 'maximum', 'pattern'] as $k) {
            if ($this->$k !== null) {
                $s[$k] = $this->$k;
            }
        }
        if ($this->type === 'object' && $this->nestedClass !== null) {
            $s = [...$s, ...InputSpec::forClass($this->nestedClass)->jsonSchema()];
            if ($this->nullable) {
                $s['type'] = ['object', 'null'];
            }
        }
        if ($this->type === 'array') {
            if ($this->itemsType === 'object' && $this->nestedClass !== null) {
                $s['items'] = InputSpec::forClass($this->nestedClass)->jsonSchema();
            } elseif ($this->itemsType !== null) {
                $s['items'] = ['type' => $this->itemsType];
            }
        }
        if ($this->hasDefault) {
            $d = $this->default instanceof \BackedEnum ? $this->default->value : $this->default;
            if (is_scalar($d) || is_array($d) || $d === null) {
                $s['default'] = $d;
            }
        }
        if ($this->example !== null) {
            $s['examples'] = [$this->example];
        }

        return $s;
    }
}
