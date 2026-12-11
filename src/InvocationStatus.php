<?php

declare(strict_types=1);

namespace Cohete\Mcp;

/** How an invocation ended, for the OnInvoke hook. */
enum InvocationStatus: string
{
    /** The use case ran and succeeded. */
    case Ok = 'ok';
    /** Refused BEFORE running the handler: invalid input, missing confirmation, not allowed, no secrets destination. */
    case Rejected = 'rejected';
    /** The handler ran (or started) and failed. */
    case Failed = 'failed';
    /** The client gave up (a streaming use case was unsubscribed). */
    case Cancelled = 'cancelled';
}
