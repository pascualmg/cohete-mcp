<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Mcp\McpOptions;
use Cohete\UseCase\Mcp\McpServerFactory;
use Cohete\UseCase\Mcp\UseCaseDispatcher;
use Cohete\UseCase\Tests\Support\ArrayContainer;
use Cohete\UseCase\Tests\Support\Boom;
use Cohete\UseCase\Tests\Support\Calls;
use Cohete\UseCase\Tests\Support\Divide;
use Cohete\UseCase\Tests\Support\FindThing;
use Cohete\UseCase\Tests\Support\Mint;
use Cohete\UseCase\Tests\Support\NotForMcp;
use Cohete\UseCase\Tests\Support\Ping;
use Cohete\UseCase\Tests\Support\SaveProfile;
use Cohete\UseCase\UseCases;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Request\ListToolsRequest;
use PhpMcp\Server\Exception\McpServerException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class McpDispatcherTest extends TestCase
{
    private function dispatcher(?array $tools = null): UseCaseDispatcher
    {
        $useCases = new UseCases(
            new ArrayContainer([Calls::class => new Calls()]),
            [Ping::class, Divide::class, SaveProfile::class, FindThing::class, Boom::class, Mint::class, NotForMcp::class],
        );
        $server = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(tools: $tools));
        $ref = new \ReflectionObject($server->getProtocol());
        $prop = $ref->getProperty('dispatcher');
        $dispatcher = $prop->getValue($server->getProtocol());
        $this->assertInstanceOf(UseCaseDispatcher::class, $dispatcher);

        return $dispatcher;
    }

    /** @return list<string> */
    private function listed(UseCaseDispatcher $d): array
    {
        return array_map(static fn ($t) => $t->name, $d->handleToolList(new ListToolsRequest(1))->tools);
    }

    public function test_cuando_se_listan_las_tools_entonces_salen_con_el_esquema_del_dto_y_sin_las_marcadas_mcp_false(): void
    {
        // Dado
        $dispatcher = $this->dispatcher();

        // Cuando
        $tools = $dispatcher->handleToolList(new ListToolsRequest(1))->tools;
        $byName = [];
        foreach ($tools as $t) {
            $byName[$t->name] = $t;
        }

        // Entonces
        $this->assertSame(['boom', 'math_divide', 'ping', 'profile_save', 'thing_find', 'vault_mint'], array_keys($byName));
        $this->assertSame(['a', 'b'], $byName['math_divide']->inputSchema['required']);
        $this->assertTrue($byName['ping']->annotations?->readOnlyHint);
    }

    public function test_dado_una_lista_blanca_cuando_se_listan_y_se_llaman_entonces_solo_existen_las_permitidas(): void
    {
        // Dado
        $dispatcher = $this->dispatcher(['ping', 'math:divide']);

        // Cuando
        $listed = $this->listed($dispatcher);

        // Entonces
        $this->assertSame(['math_divide', 'ping'], $listed);
        $this->expectException(McpServerException::class);
        $dispatcher->handleToolCall(new CallToolRequest(2, 'boom', []));
    }

    public function test_dado_una_lista_blanca_con_un_nombre_que_no_existe_cuando_se_construye_entonces_falla(): void
    {
        // Cuando / Entonces
        $this->expectException(\InvalidArgumentException::class);
        $this->dispatcher(['nope']);
    }

    public function test_cuando_se_llama_a_una_tool_entonces_el_resultado_es_json_en_texto(): void
    {
        // Dado
        $dispatcher = $this->dispatcher();

        // Cuando
        $result = $dispatcher->handleToolCall(new CallToolRequest(2, 'math_divide', ['a' => 9, 'b' => 3]));

        // Entonces
        $this->assertFalse($result->isError);
        $this->assertSame(['result' => 3], json_decode($result->content[0]->text, true));
    }

    public function test_cuando_los_argumentos_no_son_validos_entonces_es_un_resultado_de_error_con_el_campo_para_que_el_modelo_corrija(): void
    {
        // Dado
        $dispatcher = $this->dispatcher();

        // Cuando
        $result = $dispatcher->handleToolCall(new CallToolRequest(2, 'math_divide', ['a' => 'x']));

        // Entonces
        $this->assertTrue($result->isError);
        $error = json_decode($result->content[0]->text, true)['error'];
        $this->assertSame('validation', $error['kind']);
        $this->assertArrayHasKey('a', $error['fields']);
        $this->assertSame('Required', $error['fields']['b']);
    }

    public function test_cuando_los_errores_de_dominio_o_inesperados_llegan_entonces_se_renderizan_como_en_la_consola(): void
    {
        // Dado
        $dispatcher = $this->dispatcher();

        // Cuando
        $notFound = $dispatcher->handleToolCall(new CallToolRequest(1, 'thing_find', ['id' => 'x']));
        $rule = $dispatcher->handleToolCall(new CallToolRequest(2, 'math_divide', ['a' => 1, 'b' => 0]));
        $boom = $dispatcher->handleToolCall(new CallToolRequest(3, 'boom', []));

        // Entonces
        $this->assertSame('not_found', json_decode($notFound->content[0]->text, true)['error']['kind']);
        $this->assertSame('division_by_zero', json_decode($rule->content[0]->text, true)['error']['code']);
        $text = $boom->content[0]->text;
        $this->assertSame('internal', json_decode($text, true)['error']['kind']);
        $this->assertStringNotContainsString('SQLSTATE', $text);
    }

    public function test_dado_un_resultado_con_secreto_cuando_no_hay_destino_en_mcp_entonces_ni_se_ejecuta_ni_el_secreto_sale(): void
    {
        // Dado
        $dispatcher = $this->dispatcher();

        // Cuando
        $result = $dispatcher->handleToolCall(new CallToolRequest(2, 'vault_mint', ['name' => 'main']));

        // Entonces
        $this->assertTrue($result->isError);
        $this->assertSame('secrets_destination_missing', json_decode($result->content[0]->text, true)['error']['code']);
    }
}
