<?php

declare(strict_types=1);

namespace Cohete\Mcp\Attribute;

use Attribute;

/**
 * Describes an input DTO property for the JSON Schema, the console help and the validation.
 * Type, required, default and enum come from the PHP type itself; this adds the rest.
 *
 * - items: type of the elements of an `array` property: 'string', 'int', 'float', 'bool' or a DTO class.
 * - format: JSON Schema `format` of the property (see `Cohete\Mcp\Schema\Format`: uri, email, date, cents...).
 *   Also on the properties of a result class, for the output schema.
 * - sensitive: personal or private data (an email, a phone) that the console may take inline, but that is never echoed
 *   in an error and never reaches the `OnInvoke` hook. `#[Secret]` is the stronger form: not even inline.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Field
{
    public function __construct(
        public string $description = '',
        public ?int $minLength = null,
        public ?int $maxLength = null,
        public int|float|null $minimum = null,
        public int|float|null $maximum = null,
        public ?string $pattern = null,
        public ?string $items = null,
        public mixed $example = null,
        public ?string $format = null,
        public bool $sensitive = false,
    ) {
    }
}
