<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;
use Throwable;

use function React\Async\async;

/**
 * php-mcp/server processes a message synchronously, but a use case is asynchronous. Each incoming
 * message runs in its own fiber: the dispatcher can `await()` the use case's promise, the fiber
 * suspends, the event loop keeps serving everybody else, and the response is sent when it finishes.
 */
final class Fibers
{
    /**
     * @param callable(): void $work
     * @return PromiseInterface<null> settles (always fulfilled) when the work is done
     */
    public static function spawn(callable $work, ?LoggerInterface $logger = null): PromiseInterface
    {
        return async(static function () use ($work): null {
            $work();

            return null;
        })()->then(null, static function (Throwable $e) use ($logger): null {
            $logger?->error('MCP message handling failed: ' . $e->getMessage(), ['exception' => $e]);

            return null;
        });
    }
}
