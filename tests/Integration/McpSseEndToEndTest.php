<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Integration;

use PHPUnit\Framework\TestCase;
use React\Http\Browser;

use function React\Async\await;

/**
 * End to end against the REAL server (examples/serve.php, a child process) on a free port: the HTTP
 * server of Cohete with the MCP over SSE mounted in the same event loop.
 */
final class McpSseEndToEndTest extends TestCase
{
    private const TOKEN = 'integration-test-token-0123456789';

    /** @var array<int, resource> */
    private array $processes = [];
    private string $secretsDir;

    protected function setUp(): void
    {
        $this->secretsDir = sys_get_temp_dir() . '/cohete-usecase-e2e-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        foreach (glob($this->secretsDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->secretsDir);
    }

    /** Starts examples/serve.php on a free port and waits until it listens. @param array<string, string> $env */
    private function startServer(array $env = []): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/serve.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH'), 'HOST' => '127.0.0.1', 'PORT' => (string) $port, 'EXAMPLE_SECRETS_DIR' => $this->secretsDir] + $env,
        );
        $this->assertIsResource($process);
        $this->processes[] = $process;

        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return "http://127.0.0.1:$port";
            }
            usleep(100_000);
        }
        $this->fail('The example server did not start');
    }

    /** @return array<string, mixed> */
    private function initialize(McpSseClient $client): array
    {
        $init = $client->request('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'phpunit', 'version' => '1.0'],
        ]);
        $client->notify('notifications/initialized');

        return $init;
    }

    public function test_dado_el_servidor_real_cuando_se_hace_el_ciclo_mcp_completo_entonces_initialize_tools_list_y_tools_call_funcionan_por_sse(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);
        $client = new McpSseClient($base, self::TOKEN);

        // Cuando
        $status = $client->open();
        $init = $this->initialize($client);
        $list = $client->request('tools/list');
        $call = $client->request('tools/call', ['name' => 'bar_find', 'arguments' => ['slug' => 'demo']]);
        $client->close();

        // Entonces
        $this->assertSame(200, $status);
        $this->assertStringContainsString('/mcp/message?clientId=sse_', (string) $client->endpoint());
        $this->assertSame('cohete-usecase-example', $init['result']['serverInfo']['name']);
        $names = array_map(static fn (array $t) => $t['name'], $list['result']['tools']);
        $this->assertSame(['bar_find', 'bar_register'], $names);
        $register = $list['result']['tools'][1];
        $this->assertSame(['slug', 'name'], $register['inputSchema']['required']);
        $this->assertSame(['free', 'pro'], $register['inputSchema']['properties']['plan']['enum']);
        $this->assertFalse($call['result']['isError']);
        $this->assertSame(['slug' => 'demo', 'name' => 'Demo Bar', 'plan' => 'free'], json_decode($call['result']['content'][0]['text'], true));
    }

    public function test_cuando_se_llama_a_una_tool_con_entrada_invalida_o_un_dominio_que_falla_entonces_el_resultado_es_de_error_con_su_campo(): void
    {
        // Dado
        $client = new McpSseClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);
        $client->open();
        $this->initialize($client);

        // Cuando
        $invalid = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'ab', 'plan' => 'gold']]);
        $missing = $client->request('tools/call', ['name' => 'bar_find', 'arguments' => ['slug' => 'nope']]);
        $client->close();

        // Entonces
        $this->assertTrue($invalid['result']['isError']);
        $fields = json_decode($invalid['result']['content'][0]['text'], true)['error']['fields'];
        $this->assertSame('At least 3 characters', $fields['slug']);
        $this->assertSame('Required', $fields['name']);
        $this->assertSame('Must be one of: free, pro', $fields['plan']);
        $this->assertTrue($missing['result']['isError']);
        $this->assertSame('not_found', json_decode($missing['result']['content'][0]['text'], true)['error']['kind']);
    }

    public function test_dado_un_caso_de_uso_con_secreto_cuando_se_llama_por_mcp_entonces_la_respuesta_no_lo_trae_y_esta_en_un_fichero_0600(): void
    {
        // Dado
        $client = new McpSseClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);
        $client->open();
        $this->initialize($client);

        // Cuando
        $call = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'e2e-bar', 'name' => 'E2E Bar', 'plan' => 'pro']]);
        $client->close();

        // Entonces
        $this->assertFalse($call['result']['isError'], $call['result']['content'][0]['text']);
        $text = $call['result']['content'][0]['text'];
        $payload = json_decode($text, true);
        $this->assertSame('e2e-bar', $payload['slug']);
        $this->assertArrayNotHasKey('password', $payload);
        $file = $payload['secrets_file'];
        $this->assertStringStartsWith($this->secretsDir, $file);
        $password = trim((string) file_get_contents($file));
        $this->assertSame(24, strlen($password));
        $this->assertStringNotContainsString($password, $text);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
    }

    public function test_cuando_no_hay_token_o_es_incorrecto_entonces_el_sse_y_los_mensajes_dan_401_y_no_hay_nada_abierto(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);

        // Cuando
        $sinToken = (new McpSseClient($base, null))->open();
        $malToken = (new McpSseClient($base, 'wrong-token-wrong-token-1'))->open();
        $post = (new McpSseClient($base, null))->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $base . '/mcp/message?clientId=sse_x');
        $browser = (new Browser())->withRejectErrorResponse(false);
        $queryToken = await($browser->get($base . '/mcp/sse?token=' . self::TOKEN))->getStatusCode();
        $origin = await($browser->get($base . '/mcp/sse', ['Authorization' => 'Bearer ' . self::TOKEN, 'Origin' => 'https://evil.example']))->getStatusCode();

        // Entonces
        $this->assertSame(401, $sinToken);
        $this->assertSame(401, $malToken);
        $this->assertSame(401, $post);
        $this->assertSame(401, $queryToken, 'El token por query string no vale');
        $this->assertSame(403, $origin, 'Un Origin de navegador no listado se rechaza');
    }

    public function test_dado_el_servidor_sin_token_configurado_cuando_arranca_entonces_se_niega_a_arrancar(): void
    {
        // Dado
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/serve.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH'), 'PORT' => '0'],
        );

        // Cuando
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        // Entonces
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('does not start without a token', $stderr);
    }

    public function test_dado_una_lista_blanca_de_tools_cuando_se_pide_la_lista_y_se_llama_a_una_no_permitida_entonces_no_existe(): void
    {
        // Dado
        $client = new McpSseClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN, 'EXAMPLE_MCP_TOOLS' => 'bar_find']), self::TOKEN);
        $client->open();
        $this->initialize($client);

        // Cuando
        $list = $client->request('tools/list');
        $forbidden = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'abc', 'name' => 'X']]);
        $client->close();

        // Entonces
        $this->assertSame(['bar_find'], array_map(static fn (array $t) => $t['name'], $list['result']['tools']));
        $this->assertArrayHasKey('error', $forbidden);
        $this->assertStringContainsString("Unknown tool 'bar_register'", $forbidden['error']['message']);
    }

    public function test_dado_el_endpoint_http_opcional_cuando_se_llama_con_y_sin_token_entonces_solo_responde_a_los_casos_de_uso_http(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);
        $browser = (new Browser())->withRejectErrorResponse(false);
        $auth = ['Authorization' => 'Bearer ' . self::TOKEN];

        // Cuando
        $ok = await($browser->post($base . '/usecases/bar:find', $auth, '{"slug":"demo"}'));
        $notFound = await($browser->post($base . '/usecases/bar:find', $auth, '{"slug":"nope"}'));
        $invalid = await($browser->post($base . '/usecases/bar:find', $auth, '{}'));
        $notHttp = await($browser->post($base . '/usecases/bar:register', $auth, '{"slug":"abc","name":"X"}'));
        $anon = await($browser->post($base . '/usecases/bar:find', [], '{"slug":"demo"}'));

        // Entonces
        $this->assertSame(200, $ok->getStatusCode());
        $this->assertSame('Demo Bar', json_decode((string) $ok->getBody(), true)['name']);
        $this->assertSame(404, $notFound->getStatusCode());
        $this->assertSame(400, $invalid->getStatusCode());
        $this->assertSame(404, $notHttp->getStatusCode(), 'bar:register no esta marcado http');
        $this->assertSame(401, $anon->getStatusCode());
    }
}
