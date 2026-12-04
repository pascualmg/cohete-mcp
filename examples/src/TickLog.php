<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

/** Where `logs:follow` notes each tick it produces (a file, if configured): lets a test see when the producer stops. */
final class TickLog
{
    public function __construct(private readonly ?string $file = null)
    {
    }

    public function tick(int $n): void
    {
        if ($this->file !== null) {
            file_put_contents($this->file, "$n\n", FILE_APPEND);
        }
    }
}
