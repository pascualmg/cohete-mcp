<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Channel;
use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\McpStreamableHttpHandler;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\WhoAmI;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServer;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use Cohete\Mcp\UseCases;
use PhpMcp\Schema\Request\CallToolRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use React\Http\Message\ServerRequest;

use function React\Async\await;

/** Who calls: the Authenticator gives a Principal, and the handler gets it in an Invocation, whatever the channel. */
final class ActorTest extends TestCase
{
    private const OPERATOR_TOKEN = 'operator-token-0123456789abcdef';
    private const OTHER_TOKEN = 'other-operator-token-0123456789';

    /** @var list<McpServer> */
    private array $servers = [];

    protected function tearDown(): void
    {
        // A bound server keeps a periodic session GC timer on the global loop: stop it, or the process never exits.
        foreach ($this->servers as $server) {
            $server->server->getSessionManager()->stopGcTimer();
        }
    }

    /** MCP Streamable HTTP in process, as UseCases::streamableTransport() builds it, keeping the server to stop it. */
    private function mcpHandler(UseCases $useCases, McpHttpOptions $options): McpStreamableHttpHandler
    {
        $transport = new StreamableHttpTransport(new NullLogger());
        $this->servers[] = $server = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions());
        $server->bind($transport);

        return new McpStreamableHttpHandler($transport, $options);
    }

    private function useCases(): UseCases
    {
        return new UseCases(new ArrayContainer(), [WhoAmI::class]);
    }

    private function options(): McpHttpOptions
    {
        return new McpHttpOptions(authenticator: new BearerTokenAuthenticator([
            self::OPERATOR_TOKEN => new Principal('op-1', 'Ada', ['platform']),
            self::OTHER_TOKEN => new Principal('op-2', 'Grace', ['platform']),
        ]));
    }

    private function resolve(mixed $response): ResponseInterface
    {
        $response = $response instanceof ResponseInterface ? $response : await($response);
        \assert($response instanceof ResponseInterface);

        return $response;
    }

    /** @param array<string, mixed> $body @param array<string, string> $headers */
    private function mcpPost(McpStreamableHttpHandler $handler, string $token, array $body, array $headers = []): ResponseInterface
    {
        return $this->resolve($handler(new ServerRequest('POST', 'http://localhost/mcp', [
            'Authorization' => "Bearer $token", 'Accept' => 'application/json', 'Content-Type' => 'application/json', ...$headers,
        ], json_encode($body, JSON_THROW_ON_ERROR)), []));
    }

    private function mcpSession(McpStreamableHttpHandler $handler, string $token): string
    {
        $init = $this->mcpPost($handler, $token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
        ]]);
        $session = $init->getHeaderLine('Mcp-Session-Id');
        $this->mcpPost($handler, $token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Mcp-Session-Id' => $session]);

        return $session;
    }

    public function test_dado_un_bearer_de_un_operador_cuando_se_invoca_entonces_la_invocacion_lleva_su_principal(): void
    {
        // Dado
        $useCases = $this->useCases();
        $options = $this->options();
        $endpoint = new UseCaseEndpoint($useCases->catalog(), $useCases->runner(), $options);
        $mcp = $this->mcpHandler($useCases, $options);
        $session = $this->mcpSession($mcp, self::OPERATOR_TOKEN);

        // Cuando
        $http = $this->resolve($endpoint(new ServerRequest('POST', 'http://localhost/usecases/who:am-i', ['Authorization' => 'Bearer ' . self::OPERATOR_TOKEN], '{}'), ['name' => 'who:am-i']));
        $call = $this->mcpPost($mcp, self::OPERATOR_TOKEN, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'who_am-i', 'arguments' => new \stdClass()]], ['Mcp-Session-Id' => $session]);

        // Entonces
        $byHttp = json_decode((string) $http->getBody(), true);
        $this->assertSame(['op-1', 'Ada', ['platform'], 'http'], [$byHttp['id'], $byHttp['name'], $byHttp['roles'], $byHttp['channel']]);
        $result = json_decode((string) $call->getBody(), true)['result'];
        $this->assertFalse($result['isError'], (string) $call->getBody());
        $byMcp = json_decode($result['content'][0]['text'], true);
        $this->assertSame(['op-1', 'Ada', ['platform'], 'mcp'], [$byMcp['id'], $byMcp['name'], $byMcp['roles'], $byMcp['channel']]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16,}$/', $byMcp['request_id']);
        $this->assertNotSame($byHttp['request_id'], $byMcp['request_id']);
    }

    public function test_dado_una_sesion_mcp_abierta_por_un_operador_cuando_otro_token_valido_la_usa_entonces_no_existe_para_el(): void
    {
        // Dado
        $useCases = $this->useCases();
        $mcp = $this->mcpHandler($useCases, $this->options());
        $session = $this->mcpSession($mcp, self::OPERATOR_TOKEN);

        // Cuando
        $response = $this->mcpPost($mcp, self::OTHER_TOKEN, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'who_am-i', 'arguments' => new \stdClass()]], ['Mcp-Session-Id' => $session]);

        // Entonces
        $this->assertSame(404, $response->getStatusCode());
        $this->assertStringNotContainsString('Ada', (string) $response->getBody());
    }

    public function test_dado_la_consola_cuando_la_app_resuelve_el_principal_entonces_el_handler_lo_recibe_y_si_no_lo_resuelve_es_nulo(): void
    {
        // Dado
        $useCases = $this->useCases();
        $run = static function (?Principal $principal) use ($useCases): array {
            $out = fopen('php://memory', 'w+');
            $err = fopen('php://memory', 'w+');
            (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err, principal: $principal))->run(['bin/console', 'who:am-i', '--json']);
            rewind($out);

            return json_decode((string) stream_get_contents($out), true);
        };

        // Cuando
        $operator = $run(new Principal('op-1', 'Ada'));
        $nobody = $run(null);

        // Entonces
        $this->assertSame(['op-1', 'Ada', 'console'], [$operator['id'], $operator['name'], $operator['channel']]);
        $this->assertSame([null, null, 'console'], [$nobody['id'], $nobody['name'], $nobody['channel']]);
    }

    public function test_dado_mcp_por_stdio_cuando_la_app_dice_quien_es_entonces_el_handler_lo_recibe(): void
    {
        // Dado
        $useCases = $this->useCases();
        $dispatcher = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(), new Principal('op-1', 'Ada'))->dispatcher;

        // Cuando
        $result = $dispatcher->handleToolCall(new CallToolRequest(1, 'who_am-i', []));

        // Entonces
        $data = json_decode($result->content[0]->text, true);
        $this->assertSame(['op-1', 'mcp'], [$data['id'], $data['channel']]);
    }

    public function test_dado_un_bearer_sin_principal_asignado_cuando_se_autentica_entonces_es_un_principal_sin_id(): void
    {
        // Dado
        $auth = new BearerTokenAuthenticator('plain-token-0123456789');

        // Cuando
        $principal = $auth->authenticate(new ServerRequest('POST', 'http://localhost/mcp', ['Authorization' => 'Bearer plain-token-0123456789']));
        $nobody = $auth->authenticate(new ServerRequest('POST', 'http://localhost/mcp', ['Authorization' => 'Bearer wrong-token-0123456789']));

        // Entonces
        $this->assertNotNull($principal);
        $this->assertNull($principal->id);
        $this->assertNull($nobody);
        $this->assertSame(Channel::Mcp, Channel::from('mcp'));
    }
}
