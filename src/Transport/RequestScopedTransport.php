<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use PhpMcp\Schema\JsonRpc\Message;
use React\Promise\PromiseInterface;

/**
 * A transport that can route a server-to-client message to the connection of ONE request. Streamable HTTP
 * needs it: the progress of a tool call travels in the SSE response of that very POST.
 */
interface RequestScopedTransport
{
    /** @return PromiseInterface<mixed> */
    public function sendForRequest(Message $message, string $sessionId, string|int $requestId): PromiseInterface;
}
