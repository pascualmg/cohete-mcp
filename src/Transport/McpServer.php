<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Cohete\Mcp\Principal;
use PhpMcp\Schema\JsonRpc\Message;
use PhpMcp\Server\Contracts\ServerTransportInterface;
use PhpMcp\Server\Server;

/**
 * A php-mcp Server serving the use cases, plus the glue to a transport: progress notifications of
 * streaming use cases go out through it, and a client that goes away cancels what it had running.
 */
final class McpServer
{
    public function __construct(public readonly Server $server, public readonly UseCaseDispatcher $dispatcher)
    {
    }

    /**
     * Binds a transport that someone else feeds (Cohete's HTTP handlers). When a client disconnects (or a request's
     * connection drops) the use cases it had running are cancelled: their Observables are unsubscribed. When the
     * transport closes, the session gc timer stops.
     */
    public function bind(ServerTransportInterface $transport): void
    {
        $this->server->getProtocol()->bindTransport($transport);
        $this->wire($transport);
        if ($transport instanceof KnowsPrincipals) {
            $this->dispatcher->setPrincipals(static fn (?string $sessionId): ?Principal => $sessionId === null ? null : $transport->principalOf($sessionId));
        }
        $transport->on('client_disconnected', fn (string $sessionId) => $this->dispatcher->cancelSession($sessionId));
        $transport->on('request_aborted', fn (string $sessionId, string $requestId) => $this->dispatcher->cancel($sessionId, $requestId));
        $sessions = $this->server->getSessionManager();
        $sessions->startGcTimer();
        // The transport closed (McpStreamableHttpHandler::close()): its periodic timer must not keep the loop alive.
        $transport->on('close', static fn () => $sessions->stopGcTimer());
        $transport->listen();
    }

    /**
     * Blocking: serves a transport that owns its own I/O (stdio). A closed stdin does NOT cancel what is running
     * (`echo '{...}' | bin/mcp` waits for the answer); `notifications/cancelled` does.
     */
    public function serve(ServerTransportInterface $transport): void
    {
        $this->wire($transport);
        $this->server->listen($transport);
    }

    private function wire(ServerTransportInterface $transport): void
    {
        $this->dispatcher->setNotifier(static function (Message $notification, string $sessionId, string|int $requestId) use ($transport): void {
            $sent = $transport instanceof RequestScopedTransport
                ? $transport->sendForRequest($notification, $sessionId, $requestId)
                : $transport->sendMessage($notification, $sessionId);
            $sent->then(null, static fn () => null); // a client that left does not need its progress
        });
    }
}
