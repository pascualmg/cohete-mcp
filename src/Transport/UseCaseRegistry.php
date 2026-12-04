<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use PhpMcp\Server\Registry;

/**
 * php-mcp's Registry, empty: the tools live in the Catalog. It only says it "has elements" so that
 * `Server::listen()` does not warn that there are none.
 */
final class UseCaseRegistry extends Registry
{
    public function hasElements(): bool
    {
        return true;
    }
}
