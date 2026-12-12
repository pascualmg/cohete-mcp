<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use PHPUnit\Framework\TestCase;

/** End to end against the REAL server (child process, free port) over MCP Streamable HTTP: one endpoint, `/mcp`. */
final class McpStreamableHttpEndToEndTest extends TestCase
{
    use StartsExampleServer;

    public function test_dado_el_servidor_real_cuando_se_hace_el_ciclo_mcp_completo_por_streamable_http_entonces_initialize_tools_list_y_tools_call_funcionan(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);

        // Cuando
        $initResponse = $client->initialize();
        $list = $client->request('tools/list');
        $call = $client->request('tools/call', ['name' => 'bar_find', 'arguments' => ['slug' => 'demo']]);

        // Entonces
        $this->assertSame(200, $initResponse->getStatusCode());
        $this->assertStringStartsWith('application/json', $initResponse->getHeaderLine('Content-Type'), 'Con ambos en Accept, JSON');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $initResponse->getHeaderLine('Mcp-Session-Id'));
        $this->assertSame('cohete-mcp-example', McpStreamableClient::decode($initResponse)['result']['serverInfo']['name']);
        $this->assertSame(['bar_find', 'bar_import', 'bar_register', 'bar_unpublish', 'logs_follow'], array_map(static fn (array $t) => $t['name'], $list['result']['tools']));
        $this->assertFalse($call['result']['isError']);
        $this->assertSame(['slug' => 'demo', 'name' => 'Demo Bar', 'plan' => 'free'], json_decode($call['result']['content'][0]['text'], true));
    }

    public function test_dado_un_cliente_que_solo_acepta_event_stream_cuando_llama_a_una_tool_entonces_la_respuesta_viaja_como_sse(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN, 'text/event-stream');
        $client->initialize();

        // Cuando
        $response = $client->raw('POST', json_encode(['jsonrpc' => '2.0', 'id' => 9, 'method' => 'tools/call', 'params' => ['name' => 'bar_find', 'arguments' => ['slug' => 'demo']]], JSON_THROW_ON_ERROR));
        $decoded = McpStreamableClient::decode($response);

        // Entonces
        $this->assertStringStartsWith('text/event-stream', $response->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith("event: message\ndata: ", (string) $response->getBody());
        $this->assertSame(9, $decoded['id']);
        $this->assertFalse($decoded['result']['isError']);
    }

    public function test_cuando_se_llama_a_una_tool_con_entrada_invalida_entonces_el_resultado_es_de_error_con_su_campo_y_el_secreto_no_viaja(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);
        $client->initialize();

        // Cuando
        $invalid = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'ab']]);
        $ok = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'sh-bar', 'name' => 'Sh']]);

        // Entonces
        $this->assertTrue($invalid['result']['isError']);
        $this->assertSame('At least 3 characters', json_decode($invalid['result']['content'][0]['text'], true)['error']['fields']['slug']);
        $payload = json_decode($ok['result']['content'][0]['text'], true);
        $password = trim((string) file_get_contents($payload['secrets_file']));
        $this->assertSame(24, strlen($password));
        $this->assertStringNotContainsString($password, $ok['result']['content'][0]['text']);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($payload['secrets_file'])), -4));
    }

    public function test_cuando_no_hay_token_o_es_incorrecto_o_el_origin_es_ajeno_entonces_ningun_metodo_pasa(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);
        $anon = new McpStreamableClient($base, null);
        $wrong = new McpStreamableClient($base, 'wrong-token-wrong-token-1');
        $good = new McpStreamableClient($base, self::TOKEN);
        $init = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], JSON_THROW_ON_ERROR);

        // Cuando
        $statuses = [
            $anon->raw('POST', $init)->getStatusCode(),
            $anon->raw('GET')->getStatusCode(),
            $anon->raw('DELETE', '', ['Mcp-Session-Id' => 'x'])->getStatusCode(),
            $wrong->raw('POST', $init)->getStatusCode(),
            $good->raw('POST', $init, ['Origin' => 'https://evil.example'])->getStatusCode(),
        ];

        // Entonces
        $this->assertSame([401, 401, 401, 401, 403], $statuses);
    }

    public function test_dado_el_ciclo_de_sesion_cuando_falta_la_cabecera_es_desconocida_o_se_cierra_entonces_responde_400_404_y_204(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);
        $client->initialize();
        $call = json_encode(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list'], JSON_THROW_ON_ERROR);

        // Cuando
        $sinCabecera = $client->raw('POST', $call, withSession: false)->getStatusCode();
        $desconocida = $client->raw('POST', $call, ['Mcp-Session-Id' => 'ffffffffffffffffffffffffffffffff'])->getStatusCode();
        $notificacion = $client->raw('POST', json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], JSON_THROW_ON_ERROR));
        $cierre = $client->raw('DELETE')->getStatusCode();
        $trasCierre = $client->raw('POST', $call)->getStatusCode();
        $cierreDoble = $client->raw('DELETE')->getStatusCode();

        // Entonces
        $this->assertSame(400, $sinCabecera);
        $this->assertSame(404, $desconocida);
        $this->assertSame(202, $notificacion->getStatusCode());
        $this->assertSame('', (string) $notificacion->getBody());
        $this->assertSame(204, $cierre);
        $this->assertSame(404, $trasCierre);
        $this->assertSame(404, $cierreDoble);
    }

    public function test_dado_el_limite_de_sesiones_cuando_se_pide_una_mas_entonces_503_y_al_cerrar_una_vuelve_a_caber(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN, 'EXAMPLE_MCP_MAX_CLIENTS' => '1']);
        $first = new McpStreamableClient($base, self::TOKEN);
        $second = new McpStreamableClient($base, self::TOKEN);

        // Cuando
        $ok = $first->initialize()->getStatusCode();
        $full = $second->initialize()->getStatusCode();
        $first->raw('DELETE');
        $again = $second->initialize()->getStatusCode();

        // Entonces
        $this->assertSame(200, $ok);
        $this->assertSame(503, $full);
        $this->assertSame(200, $again);
    }

    public function test_dado_una_lista_blanca_de_tools_cuando_se_llama_a_una_no_permitida_entonces_no_existe(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN, 'EXAMPLE_MCP_TOOLS' => 'bar_find']), self::TOKEN);
        $client->initialize();

        // Cuando
        $list = $client->request('tools/list');
        $forbidden = $client->request('tools/call', ['name' => 'bar_register', 'arguments' => ['slug' => 'abc', 'name' => 'X']]);

        // Entonces
        $this->assertSame(['bar_find'], array_map(static fn (array $t) => $t['name'], $list['result']['tools']));
        $this->assertStringContainsString("Unknown tool 'bar_register'", $forbidden['error']['message']);
    }

    public function test_dado_el_stream_independiente_cuando_se_abre_con_get_entonces_es_event_stream_y_solo_uno_por_sesion(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);
        $client = new McpStreamableClient($base, self::TOKEN);
        $client->initialize();
        $browser = (new \React\Http\Browser())->withRejectErrorResponse(false);
        $headers = ['Authorization' => 'Bearer ' . self::TOKEN, 'Accept' => 'text/event-stream', 'Mcp-Session-Id' => (string) $client->sessionId];

        // Cuando
        $first = \React\Async\await($browser->requestStreaming('GET', $base . '/mcp', $headers));
        $second = \React\Async\await($browser->requestStreaming('GET', $base . '/mcp', $headers));
        $noAccept = $client->raw('GET', '', ['Accept' => 'application/json']);
        $first->getBody()->close();

        // Entonces
        $this->assertSame(200, $first->getStatusCode());
        $this->assertStringStartsWith('text/event-stream', $first->getHeaderLine('Content-Type'));
        $this->assertSame(409, $second->getStatusCode());
        $this->assertSame(406, $noAccept->getStatusCode());
    }

    public function test_dado_el_ejemplo_cuando_se_despublica_un_bar_por_mcp_entonces_exige_confirmar_y_responde_con_quien_fue_y_salida_estructurada(): void
    {
        // Dado
        $client = new McpStreamableClient($this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]), self::TOKEN);
        $client->initialize();

        // Cuando
        $tools = [];
        foreach ($client->request('tools/list')['result']['tools'] as $t) {
            $tools[$t['name']] = $t;
        }
        $unconfirmed = $client->request('tools/call', ['name' => 'bar_unpublish', 'arguments' => ['slug' => 'demo']]);
        $confirmed = $client->request('tools/call', ['name' => 'bar_unpublish', 'arguments' => ['slug' => 'demo', 'confirm' => 'demo']]);

        // Entonces
        $unpublish = $tools['bar_unpublish'];
        $this->assertTrue($unpublish['annotations']['destructiveHint']);
        $this->assertTrue($unpublish['annotations']['idempotentHint']);
        $this->assertContains('confirm', $unpublish['inputSchema']['required']);
        $this->assertSame('uri', $unpublish['outputSchema']['properties']['url']['format']);
        $this->assertSame('date-time', $unpublish['outputSchema']['properties']['unpublishedAt']['format']);
        $this->assertTrue($unconfirmed['result']['isError']);
        $this->assertSame('confirmation_required', json_decode($unconfirmed['result']['content'][0]['text'], true)['error']['code']);
        $this->assertFalse($confirmed['result']['isError']);
        $this->assertSame('demo', $confirmed['result']['structuredContent']['slug']);
        $this->assertSame('Example operator', $confirmed['result']['structuredContent']['by']);
    }

    public function test_when_the_handler_is_closed_the_loop_ends(): void
    {
        // Cuando
        [$exit, $out] = self::runUntilItEnds([], 2.0);

        // Entonces
        $this->assertSame(0, $exit, 'The loop must end by itself (the gc timer of php-mcp stopped): ' . $out);
        $this->assertSame("loop ended\n", $out);
    }

    public function test_closing_twice_does_not_fail(): void
    {
        // Cuando
        [$exit, $out] = self::runUntilItEnds(['twice'], 2.0);

        // Entonces
        $this->assertSame(0, $exit, $out);
        $this->assertSame("loop ended\n", $out);
    }

    /**
     * Runs tests/Integration/scripts/close-the-handler.php; kills it if it is still alive after `$guard` seconds.
     *
     * @param list<string> $args
     * @return array{int, string} exit code (-1 if it had to be killed) and its stdout (plus stderr if it failed)
     */
    private static function runUntilItEnds(array $args, float $guard): array
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/scripts/close-the-handler.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
        self::assertIsResource($process);
        $deadline = microtime(true) + $guard;
        // The exit code is only reported by the FIRST proc_get_status() that sees the process ended (later ones say -1, PHP < 8.3).
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        if ($status['running']) {
            proc_terminate($process, 9);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            return [-1, 'still running after ' . $guard . ' s'];
        }
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return [$status['exitcode'], $status['exitcode'] === 0 ? $out : $out . $err];
    }
}
