<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use PHPUnit\Framework\TestCase;
use React\Http\Browser;

use function React\Async\await;

/**
 * Streaming use cases (they return an Observable) end to end, through every adapter, against real processes:
 * the values arrive as they are emitted, and when the client cancels the producer STOPS.
 */
final class StreamingEndToEndTest extends TestCase
{
    use StartsExampleServer;
    use Ticks;

    private function browser(): Browser
    {
        return (new Browser())->withRejectErrorResponse(false);
    }

    /** @return array<string, string> */
    private function auth(array $extra = []): array
    {
        return ['Authorization' => 'Bearer ' . self::TOKEN] + $extra;
    }

    /** Starts the example server and a Streamable HTTP session on it. @return array{string, string} base url, session id */
    private function streamableSession(): array
    {
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN, 'EXAMPLE_TICKS_FILE' => $this->newTicksFile()]);
        $client = new McpStreamableClient($base, self::TOKEN);
        $client->initialize();

        return [$base, (string) $client->sessionId];
    }

    private function toolCall(int $id, string $tool, array $arguments, ?string $progressToken): string
    {
        $params = ['name' => $tool, 'arguments' => (object) $arguments];
        if ($progressToken !== null) {
            $params['_meta'] = ['progressToken' => $progressToken];
        }

        return json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => $params], JSON_THROW_ON_ERROR);
    }

    // ---------------------------------------------------------------- console

    public function test_dado_un_caso_que_emite_tres_progresos_y_un_resultado_cuando_se_ejecuta_por_la_consola_real_entonces_salen_cuatro_lineas_ndjson(): void
    {
        // Dado
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/bin/console', 'bar:import', '--items', '3', '--json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH')],
        );

        // Cuando
        $stdout = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        // Entonces
        $this->assertSame(0, $exit);
        $lines = array_map(static fn ($l) => json_decode($l, true), explode("\n", trim($stdout)));
        $this->assertCount(4, $lines);
        $this->assertSame(['progress' => 1, 'total' => 3, 'message' => 'Imported bar 1'], $lines[0]);
        $this->assertSame(['imported' => 3], $lines[3]);
    }

    public function test_dado_un_feed_sin_fin_cuando_se_pulsa_ctrl_c_en_la_consola_entonces_sale_con_130_y_el_productor_deja_de_emitir(): void
    {
        // Dado
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/bin/console', 'logs:follow', '--json'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH'), 'EXAMPLE_TICKS_FILE' => $this->newTicksFile()],
        );
        $this->assertSame('{"line":1,"text":"log line 1"}', trim((string) fgets($pipes[1])));
        fgets($pipes[1]);
        fgets($pipes[1]);

        // Cuando
        proc_terminate($process, SIGINT);
        // The exit code is only reported by the FIRST proc_get_status() that sees the process finished.
        $status = proc_get_status($process);
        for ($i = 0; $i < 50 && $status['running']; $i++) {
            usleep(100_000);
            $status = proc_get_status($process);
        }
        proc_close($process);

        // Entonces
        $this->assertFalse($status['running'], 'El proceso debia terminar con Ctrl-C');
        $this->assertSame(130, $status['exitcode']);
        $this->assertProducerStopped('SIGINT');
    }

    // ---------------------------------------------------------------- MCP stdio

    public function test_dado_un_cliente_stdio_que_pide_progreso_cuando_llama_a_un_caso_en_streaming_entonces_llegan_sus_notificaciones_de_progreso_y_despues_el_resultado(): void
    {
        // Dado
        $session = new StdioSession();

        // Cuando
        $id = $session->call('tools/call', ['name' => 'bar_import', 'arguments' => ['items' => 3], '_meta' => ['progressToken' => 'tok-1']]);
        $messages = $session->readUntil(static fn (array $m) => ($m['id'] ?? null) === $id);
        $session->close();

        // Entonces
        $progress = array_values(array_filter($messages, static fn (array $m) => ($m['method'] ?? '') === 'notifications/progress'));
        $this->assertCount(4, $progress, 'Cada valor emitido es un progreso: los 3 pasos y el resumen final');
        $this->assertSame(['tok-1', 'tok-1', 'tok-1', 'tok-1'], array_map(static fn ($m) => $m['params']['progressToken'], $progress));
        $this->assertSame([1, 2, 3, 4], array_map(static fn ($m) => $m['params']['progress'], $progress));
        $this->assertSame('{"imported":3}', $progress[3]['params']['message'], 'El ultimo valor es tambien el resultado de la llamada');
        $this->assertSame(3, $progress[0]['params']['total']);
        $this->assertSame('Imported bar 2', $progress[1]['params']['message']);
        $final = end($messages);
        $this->assertSame($id, $final['id'], 'El resultado llega despues de los progresos');
        $this->assertFalse($final['result']['isError']);
        $this->assertSame(['imported' => 3], json_decode($final['result']['content'][0]['text'], true));
    }

    public function test_dado_un_cliente_stdio_sin_progress_token_cuando_llama_a_un_caso_en_streaming_entonces_solo_recibe_el_resultado(): void
    {
        // Dado
        $session = new StdioSession();

        // Cuando
        $id = $session->call('tools/call', ['name' => 'bar_import', 'arguments' => ['items' => 3]]);
        $messages = $session->readUntil(static fn (array $m) => ($m['id'] ?? null) === $id);
        $session->close();

        // Entonces
        $this->assertCount(1, $messages);
        $this->assertSame(['imported' => 3], json_decode($messages[0]['result']['content'][0]['text'], true));
    }

    public function test_dado_un_error_a_mitad_del_stream_cuando_se_llama_por_stdio_entonces_llegan_los_progresos_previos_y_un_resultado_de_error_mapeado(): void
    {
        // Dado
        $session = new StdioSession();

        // Cuando
        $id = $session->call('tools/call', ['name' => 'bar_import', 'arguments' => ['items' => 4, 'failAt' => 3], '_meta' => ['progressToken' => 7]]);
        $messages = $session->readUntil(static fn (array $m) => ($m['id'] ?? null) === $id);
        $session->close();

        // Entonces
        $progress = array_filter($messages, static fn (array $m) => ($m['method'] ?? '') === 'notifications/progress');
        $this->assertCount(2, $progress);
        $final = end($messages);
        $this->assertTrue($final['result']['isError']);
        $error = json_decode($final['result']['content'][0]['text'], true)['error'];
        $this->assertSame('conflict', $error['kind']);
        $this->assertSame('slug_taken', $error['code']);
    }

    public function test_dado_un_feed_sin_fin_cuando_el_cliente_stdio_envia_notifications_cancelled_entonces_se_desuscribe_y_el_productor_para(): void
    {
        // Dado
        $session = new StdioSession(['EXAMPLE_TICKS_FILE' => $this->newTicksFile()]);
        $id = $session->call('tools/call', ['name' => 'logs_follow', 'arguments' => new \stdClass(), '_meta' => ['progressToken' => 'live']]);
        $seen = 0;
        $session->readUntil(static function (array $m) use (&$seen): bool {
            $seen += ($m['method'] ?? '') === 'notifications/progress' ? 1 : 0;

            return $seen >= 3;
        });

        // Cuando
        $session->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => $id, 'reason' => 'user pressed stop']]);
        $messages = $session->readUntil(static fn (array $m) => ($m['id'] ?? null) === $id);
        $session->close();

        // Entonces
        $result = end($messages)['result'];
        $this->assertTrue($result['isError']);
        $this->assertSame('cancelled', json_decode($result['content'][0]['text'], true)['error']['kind']);
        $this->assertProducerStopped('notifications/cancelled over stdio');
    }

    // ---------------------------------------------------------------- MCP Streamable HTTP

    public function test_dado_un_cliente_streamable_que_pide_progreso_cuando_llama_a_un_caso_en_streaming_entonces_la_respuesta_es_sse_con_los_progresos_y_el_resultado(): void
    {
        // Dado
        [$base, $session] = $this->streamableSession();

        // Cuando
        $response = await($this->browser()->post(
            $base . '/mcp',
            $this->auth(['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $session]),
            $this->toolCall(11, 'bar_import', ['items' => 3], 'p1'),
        ));
        $events = array_values(array_filter(explode("\n\n", trim((string) $response->getBody()))));
        $decoded = json_decode(substr((string) end($events), strlen("event: message\ndata: ")), true);

        // Entonces
        $this->assertStringStartsWith('text/event-stream', $response->getHeaderLine('Content-Type'));
        $this->assertCount(5, $events, '4 valores emitidos como progreso y la respuesta final, en la misma respuesta HTTP');
        foreach ([0, 1, 2, 3] as $i) {
            $this->assertStringContainsString('"method":"notifications/progress"', $events[$i]);
            $this->assertStringContainsString('"progressToken":"p1"', $events[$i]);
        }
        $this->assertSame(11, $decoded['id']);
        $this->assertSame(['imported' => 3], json_decode($decoded['result']['content'][0]['text'], true));
    }

    public function test_dado_un_cliente_streamable_que_solo_acepta_json_cuando_llama_a_un_caso_en_streaming_entonces_recibe_solo_el_resultado(): void
    {
        // Dado
        [$base, $session] = $this->streamableSession();

        // Cuando
        $response = await($this->browser()->post(
            $base . '/mcp',
            $this->auth(['Accept' => 'application/json', 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $session]),
            $this->toolCall(12, 'bar_import', ['items' => 3], 'p2'),
        ));

        // Entonces
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame(['imported' => 3], json_decode(McpStreamableClient::decode($response)['result']['content'][0]['text'], true));
    }

    public function test_dado_un_feed_sin_fin_cuando_el_cliente_streamable_corta_la_conexion_entonces_se_desuscribe_y_el_productor_para(): void
    {
        // Dado
        [$base, $session] = $this->streamableSession();
        $response = await($this->browser()->requestStreaming(
            'POST',
            $base . '/mcp',
            $this->auth(['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $session]),
            $this->toolCall(13, 'logs_follow', [], 'live'),
        ));
        $body = $response->getBody();
        $events = Streams::collect($body, static fn (array $e) => count($e) >= 3);
        $this->assertCount(3, $events);

        // Cuando
        $body->close();

        // Entonces
        $this->assertProducerStopped('the Streamable HTTP connection was dropped');
    }

    public function test_dado_un_feed_sin_fin_cuando_otro_post_envia_notifications_cancelled_entonces_el_stream_termina_con_cancelado_y_el_productor_para(): void
    {
        // Dado
        [$base, $session] = $this->streamableSession();
        $headers = $this->auth(['Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json', 'Mcp-Session-Id' => $session]);
        $response = await($this->browser()->requestStreaming('POST', $base . '/mcp', $headers, $this->toolCall(14, 'logs_follow', [], 'live')));
        $first = Streams::collect($response->getBody(), static fn (array $e) => count($e) >= 2);
        $this->assertCount(2, $first);

        // Cuando
        $cancelling = $this->browser()->post($base . '/mcp', $headers, json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 14]], JSON_THROW_ON_ERROR));
        $rest = Streams::collect($response->getBody(), static fn () => false); // until the server ends the stream
        $cancel = await($cancelling);

        // Entonces
        $this->assertSame(202, $cancel->getStatusCode());
        $last = end($rest);
        $this->assertSame(14, $last['data']['id']);
        $this->assertTrue($last['data']['result']['isError']);
        $this->assertSame('cancelled', json_decode($last['data']['result']['content'][0]['text'], true)['error']['kind']);
        $this->assertProducerStopped('notifications/cancelled over Streamable HTTP');
    }

    // ---------------------------------------------------------------- HTTP endpoint

    public function test_dado_el_endpoint_http_cuando_se_llama_a_un_caso_en_streaming_entonces_responde_ndjson_y_con_accept_event_stream_responde_sse(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);

        // Cuando
        $ndjson = await($this->browser()->post($base . '/usecases/bar:import', $this->auth(), '{"items":3}'));
        $sse = await($this->browser()->post($base . '/usecases/bar:import', $this->auth(['Accept' => 'text/event-stream']), '{"items":3}'));

        // Entonces
        $this->assertStringStartsWith('application/x-ndjson', $ndjson->getHeaderLine('Content-Type'));
        $lines = array_map(static fn ($l) => json_decode($l, true), explode("\n", trim((string) $ndjson->getBody())));
        $this->assertCount(4, $lines);
        $this->assertSame(['progress' => 3, 'total' => 3, 'message' => 'Imported bar 3'], $lines[2]);
        $this->assertSame(['imported' => 3], $lines[3]);
        $this->assertStringStartsWith('text/event-stream', $sse->getHeaderLine('Content-Type'));
        $frames = array_values(array_filter(explode("\n\n", trim((string) $sse->getBody()))));
        $this->assertCount(5, $frames);
        $this->assertStringStartsWith('event: item', $frames[0]);
        $this->assertStringStartsWith('event: done', $frames[4]);
    }

    public function test_dado_un_error_a_mitad_del_stream_cuando_se_llama_por_http_entonces_llegan_los_anteriores_y_la_ultima_linea_es_el_error(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN]);

        // Cuando
        $response = await($this->browser()->post($base . '/usecases/bar:import', $this->auth(), '{"items":4,"failAt":3}'));

        // Entonces
        $lines = array_map(static fn ($l) => json_decode($l, true), explode("\n", trim((string) $response->getBody())));
        $this->assertCount(3, $lines);
        $this->assertSame(2, $lines[1]['progress']);
        $this->assertSame('conflict', $lines[2]['error']['kind']);
    }

    public function test_dado_un_feed_sin_fin_cuando_el_cliente_http_corta_la_conexion_entonces_se_desuscribe_y_el_productor_para(): void
    {
        // Dado
        $base = $this->startServer(['EXAMPLE_MCP_TOKEN' => self::TOKEN, 'EXAMPLE_TICKS_FILE' => $this->newTicksFile()]);
        $response = await($this->browser()->requestStreaming('POST', $base . '/usecases/logs:follow', $this->auth(), '{}'));
        $body = $response->getBody();
        $lines = Streams::collect($body, static fn (array $l) => count($l) >= 3, sse: false);
        $this->assertSame(['line' => 1, 'text' => 'log line 1'], $lines[0]);

        // Cuando
        $body->close();

        // Entonces
        $this->assertProducerStopped('the HTTP connection was dropped');
    }
}
