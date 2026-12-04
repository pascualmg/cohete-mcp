<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use PhpMcp\Server\Transports\StdioServerTransport;

/**
 * php-mcp's stdio transport, with each message handled in its own fiber so a use case can be
 * awaited without blocking the loop. stdout carries ONLY the protocol: log to stderr.
 *
 * If stdin closes while use cases are still running (`echo '{...}' | bin/mcp`), the transport waits
 * for them to answer before closing.
 */
final class StdioTransport extends StdioServerTransport
{
    private int $pending = 0;
    private bool $closeWhenIdle = false;
    private bool $flushing = false;

    /** @param array<mixed> $arguments */
    public function emit($event, array $arguments = []): void
    {
        if ($event !== 'message') {
            parent::emit($event, $arguments);

            return;
        }
        $this->pending++;
        Fibers::spawn(fn () => parent::emit($event, $arguments), $this->logger)->then(function (): void {
            $this->pending--;
            if ($this->closeWhenIdle && $this->pending === 0) {
                $this->close();
            }
        });
    }

    public function close(): void
    {
        if ($this->pending > 0) {
            $this->closeWhenIdle = true;

            return;
        }
        // Flush what is still queued for stdout (closing it would drop it), then close for real.
        if ($this->stdout !== null && $this->stdout->isWritable() && !$this->flushing) {
            $this->flushing = true;
            $this->stdout->once('close', fn () => parent::close());
            $this->stdout->end();

            return;
        }
        parent::close();
    }
}
