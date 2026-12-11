<?php

declare(strict_types=1);

namespace Cohete\Mcp\Schema;

/**
 * Values for `#[Field(format: ...)]`, published as the JSON Schema `format` of the property (input and output).
 * They describe how to show and read a value; they do not change its type. `date-time` is set by itself on
 * `DateTimeInterface` properties.
 */
final class Format
{
    public const URI = 'uri';
    public const EMAIL = 'email';
    public const DATE = 'date';
    public const DATE_TIME = 'date-time';
    /** An integer amount of money in minor units (cents): 1250 is 12.50. */
    public const CENTS = 'cents';

    private function __construct()
    {
    }
}
