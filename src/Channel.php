<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/** Through which adapter a use case was invoked. */
enum Channel: string
{
    case Console = 'console';
    case Mcp = 'mcp';
    case Http = 'http';
}
