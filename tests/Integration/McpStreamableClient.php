<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Integration;

use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;

use function React\Async\await;

/** A real MCP client over Streamable HTTP for the tests: one endpoint, `Mcp-Session-Id`, JSON or SSE answers. */
final class McpStreamableClient
{
    private Browser $browser;
    public ?string $sessionId = null;
    private int $nextId = 1;

    public function __construct(private readonly string $baseUrl, private readonly ?string $token, private readonly string $accept = 'application/json, text/event-stream')
    {
        $this->browser = (new Browser())->withRejectErrorResponse(false)->withTimeout(10);
    }

    /** @param array<string, string> $extra */
    public function raw(string $method, string $body = '', array $extra = [], bool $withSession = true): ResponseInterface
    {
        $headers = ['Accept' => $this->accept, 'Content-Type' => 'application/json'];
        if ($this->token !== null) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        if ($withSession && $this->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        return await($this->browser->request($method, $this->baseUrl . '/mcp', $extra + $headers, $body));
    }

    /** @param array<string, mixed> $params @return array<string, mixed> the JSON-RPC response, whichever way it came */
    public function request(string $method, array $params = []): array
    {
        $response = $this->raw('POST', json_encode(['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR));
        if ($response->getHeaderLine('Mcp-Session-Id') !== '') {
            $this->sessionId = $response->getHeaderLine('Mcp-Session-Id');
        }

        return self::decode($response);
    }

    public function initialize(): ResponseInterface
    {
        $response = $this->raw('POST', json_encode(['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit', 'version' => '1.0'],
        ]], JSON_THROW_ON_ERROR), withSession: false);
        $this->sessionId = $response->getHeaderLine('Mcp-Session-Id') ?: null;
        $this->raw('POST', json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], JSON_THROW_ON_ERROR));

        return $response;
    }

    /** @return array<string, mixed> */
    public static function decode(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        if (str_starts_with($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            $data = [];
            foreach (explode("\n", $body) as $line) {
                if (str_starts_with($line, 'data: ')) {
                    $data[] = substr($line, 6);
                }
            }
            $body = implode("\n", $data);
        }
        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
