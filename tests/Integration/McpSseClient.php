<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Integration;

use React\EventLoop\Loop;
use React\Http\Browser;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Stream\ReadableStreamInterface;

use function React\Async\await;

/**
 * A real MCP client over SSE for the tests: opens the stream, reads the `endpoint` event, POSTs the
 * JSON-RPC messages and gets each answer from the stream, by id.
 */
final class McpSseClient
{
    private Browser $browser;
    private ?string $endpoint = null;
    private int $nextId = 1;
    private string $buffer = '';
    private ?Deferred $endpointReady = null;
    /** @var array<int, Deferred> */
    private array $waiting = [];
    public ?int $status = null;
    private ?ReadableStreamInterface $stream = null;

    public function __construct(private readonly string $baseUrl, private readonly ?string $token)
    {
        $this->browser = (new Browser())->withRejectErrorResponse(false)->withTimeout(10);
    }

    /** Opens the stream. Returns the HTTP status of the GET; with 200, the endpoint event is awaited. */
    public function open(): int
    {
        $this->endpointReady = new Deferred();
        $response = await(self::within($this->browser->requestStreaming('GET', $this->baseUrl . '/mcp/sse', $this->headers()), 10));
        $this->status = $response->getStatusCode();
        if ($this->status !== 200) {
            return $this->status;
        }
        $body = $response->getBody();
        \assert($body instanceof ReadableStreamInterface);
        $this->stream = $body;
        $body->on('data', fn (string $chunk) => $this->onData($chunk));
        $this->endpoint = await(self::within($this->endpointReady->promise(), 10));

        return 200;
    }

    public function close(): void
    {
        $this->stream?->close();
    }

    /** @param array<string, mixed> $params @return array<string, mixed> the JSON-RPC response */
    public function request(string $method, array $params = []): array
    {
        $id = $this->nextId++;
        $deferred = $this->waiting[$id] = new Deferred();
        $this->post(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        return await(self::within($deferred->promise(), 10));
    }

    /** @param array<string, mixed> $params */
    public function notify(string $method, array $params = []): void
    {
        $this->post(['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params]);
    }

    /** @param array<string, mixed> $message */
    public function post(array $message, ?string $endpoint = null): int
    {
        $response = await($this->postAsync($message, $endpoint));

        return $response;
    }

    /** @param array<string, mixed> $message @return PromiseInterface<int> */
    private function postAsync(array $message, ?string $endpoint): PromiseInterface
    {
        return $this->browser
            ->post($endpoint ?? (string) $this->endpoint, $this->headers() + ['Content-Type' => 'application/json'], json_encode($message, JSON_THROW_ON_ERROR))
            ->then(static fn ($r) => $r->getStatusCode());
    }

    /** @template T @param PromiseInterface<T> $promise @return PromiseInterface<T> */
    private static function within(PromiseInterface $promise, float $seconds): PromiseInterface
    {
        $deferred = new Deferred();
        $timer = Loop::addTimer($seconds, static fn () => $deferred->reject(new \RuntimeException("Timed out after {$seconds}s")));
        $promise->then(
            static function ($v) use ($deferred, $timer): void {
                Loop::cancelTimer($timer);
                $deferred->resolve($v);
            },
            static function ($e) use ($deferred, $timer): void {
                Loop::cancelTimer($timer);
                $deferred->reject($e);
            },
        );

        return $deferred->promise();
    }

    public function endpoint(): ?string
    {
        return $this->endpoint;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return $this->token === null ? [] : ['Authorization' => 'Bearer ' . $this->token];
    }

    private function onData(string $chunk): void
    {
        $this->buffer .= str_replace("\r\n", "\n", $chunk);
        while (($pos = strpos($this->buffer, "\n\n")) !== false) {
            $frame = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 2);
            $event = 'message';
            $data = [];
            foreach (explode("\n", $frame) as $line) {
                if (str_starts_with($line, 'event: ')) {
                    $event = substr($line, 7);
                } elseif (str_starts_with($line, 'data: ')) {
                    $data[] = substr($line, 6);
                }
            }
            $payload = implode("\n", $data);
            if ($event === 'endpoint') {
                $this->endpointReady?->resolve($payload);
            } elseif ($event === 'message') {
                $json = json_decode($payload, true);
                if (is_array($json) && isset($json['id'], $this->waiting[$json['id']])) {
                    $this->waiting[$json['id']]->resolve($json);
                    unset($this->waiting[$json['id']]);
                }
            }
        }
    }
}
