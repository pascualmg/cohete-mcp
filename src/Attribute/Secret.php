<?php

declare(strict_types=1);

namespace Cohete\UseCase\Attribute;

use Attribute;

/**
 * Marks a value that must never travel through stdout, MCP responses, HTTP responses or logs.
 *
 * - On a RESULT property: the value is taken out of the result and written to a 0600 file.
 * - On an INPUT property: the console does not accept it inline (it would end up in `ps` and in
 *   the shell history); it is read from a file with `--<option>-file`. Errors never echo it.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Secret
{
}
