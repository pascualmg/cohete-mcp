<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use PHPUnit\Framework\TestCase;

/** The stdio adapter, as Claude Code launches it: a child process talking JSON-RPC lines. */
final class McpStdioTest extends TestCase
{
    public function test_dado_el_proceso_stdio_cuando_se_le_envian_initialize_tools_list_y_tools_call_entonces_stdout_solo_trae_json_rpc(): void
    {
        // Dado
        $lines = [
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'bar_find', 'arguments' => ['slug' => 'demo']]],
        ];
        $input = implode("\n", array_map(static fn ($l) => json_encode($l, JSON_THROW_ON_ERROR), $lines)) . "\n";
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/bin/mcp-stdio'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            ['PATH' => (string) getenv('PATH')],
        );

        // Cuando (stdin se cierra al terminar: el servidor espera a las respuestas pendientes)
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        // Entonces
        $responses = [];
        foreach (array_filter(explode("\n", $stdout)) as $line) {
            $decoded = json_decode($line, true);
            $this->assertIsArray($decoded, "stdout solo puede llevar JSON-RPC, y salio: $line");
            $responses[$decoded['id']] = $decoded;
        }
        $this->assertSame([1, 2, 3], array_keys($responses));
        $this->assertSame(['bar_find', 'bar_import', 'bar_register', 'bar_unpublish', 'logs_follow'], array_map(static fn (array $t) => $t['name'], $responses[2]['result']['tools']));
        $this->assertSame('Demo Bar', json_decode($responses[3]['result']['content'][0]['text'], true)['name']);
    }
}
