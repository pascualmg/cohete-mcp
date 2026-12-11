<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Http\CatalogEndpoint;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\Calls;
use Cohete\Mcp\Tests\Support\DeleteThing;
use Cohete\Mcp\Tests\Support\OpsReport;
use Cohete\Mcp\Tests\Support\Ping;
use Cohete\Mcp\Tests\Support\PurgeThings;
use Cohete\Mcp\Tests\Support\Quiet;
use Cohete\Mcp\Tests\Support\ShowTicket;
use Cohete\Mcp\Tests\Support\WhoAmI;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\UseCases;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Request\ListToolsRequest;
use PhpMcp\Server\Exception\McpServerException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use React\Http\Message\ServerRequest;

use function React\Async\await;

/** `GET /commands`: what a UI may show, for THIS principal. What it does not show, it does not run either. */
final class CommandCatalogTest extends TestCase
{
    private const AUDITOR = 'auditor-token-0123456789abcdef';
    private const OPERATOR = 'operator-token-0123456789abcdef';

    private Calls $calls;

    protected function setUp(): void
    {
        $this->calls = new Calls();
    }

    /** @param list<class-string> $handlers */
    private function useCases(array $handlers): UseCases
    {
        return new UseCases(new ArrayContainer([Calls::class => $this->calls]), $handlers);
    }

    private function options(): McpHttpOptions
    {
        return new McpHttpOptions(authenticator: new BearerTokenAuthenticator([
            self::AUDITOR => new Principal('op-1', 'Ada', ['platform', 'auditor']),
            self::OPERATOR => new Principal('op-2', 'Grace', ['platform']),
        ]));
    }

    private function resolve(mixed $response): ResponseInterface
    {
        $response = $response instanceof ResponseInterface ? $response : await($response);
        \assert($response instanceof ResponseInterface);

        return $response;
    }

    /** @return array<string, mixed> */
    private function list(UseCases $useCases, ?string $token): array
    {
        $catalog = new CatalogEndpoint($useCases->catalog(), $this->options());
        $headers = $token === null ? [] : ['Authorization' => "Bearer $token"];
        $response = $this->resolve($catalog(new ServerRequest('GET', 'http://localhost/commands', $headers), []));

        return ['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getBody(), true), 'response' => $response];
    }

    private function post(UseCases $useCases, string $token, string $name, string $body = '{}'): ResponseInterface
    {
        $endpoint = new UseCaseEndpoint($useCases->catalog(), $useCases->runner(), $this->options());

        return $this->resolve($endpoint(new ServerRequest('POST', "http://localhost/commands/$name", ['Authorization' => "Bearer $token"], $body), ['name' => $name]));
    }

    /** @param list<array<string, mixed>> $commands @return list<string> */
    private static function names(array $commands): array
    {
        return array_map(static fn (array $c): string => $c['name'], $commands);
    }

    public function test_dado_un_principal_sin_el_rol_cuando_lista_entonces_no_ve_el_comando_ni_lo_puede_ejecutar(): void
    {
        // Dado
        $useCases = $this->useCases([OpsReport::class, WhoAmI::class]);
        $mcp = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(), new Principal('op-2', 'Grace', ['platform']))->dispatcher;

        // Cuando
        $operatorSees = self::names($this->list($useCases, self::OPERATOR)['body']['commands']);
        $auditorSees = self::names($this->list($useCases, self::AUDITOR)['body']['commands']);
        $hidden = $this->post($useCases, self::OPERATOR, 'ops:report');
        $inexistent = $this->post($useCases, self::OPERATOR, 'ops:nope');
        $tools = array_map(static fn ($t) => $t->name, $mcp->handleToolList(new ListToolsRequest(1))->tools);
        $mcpError = null;
        try {
            $mcp->handleToolCall(new CallToolRequest(2, 'ops_report', []));
        } catch (McpServerException $e) {
            $mcpError = $e->getMessage();
        }
        $byConsole = $this->console($useCases, null, 'ops:report');
        $ranBeforeTheAuditor = $this->calls->count;
        $allowed = $this->post($useCases, self::AUDITOR, 'ops:report');

        // Entonces
        $this->assertSame(['who:am-i'], $operatorSees);
        $this->assertSame(['ops:report', 'who:am-i'], $auditorSees);
        $this->assertSame(404, $hidden->getStatusCode());
        $this->assertSame(404, $inexistent->getStatusCode());
        $this->assertSame(str_replace('ops:nope', 'X', (string) $inexistent->getBody()), str_replace('ops:report', 'X', (string) $hidden->getBody()), 'Hidden answers exactly like inexistent');
        $this->assertSame(['who_am-i'], $tools);
        $this->assertSame("Unknown tool 'ops_report'", $mcpError);
        $this->assertSame(3, $byConsole, 'The console without a principal does not run a use case that needs a role');
        $this->assertSame(0, $ranBeforeTheAuditor, 'Nothing ran for anyone without the role');
        $this->assertSame(200, $allowed->getStatusCode());
        $this->assertSame(1, $this->calls->count);
    }

    public function test_cuando_lista_entonces_solo_los_http_con_nombre_descripcion_grupo_lectura_destructivo_confirmacion_y_esquemas(): void
    {
        // Dado
        $useCases = $this->useCases([Ping::class, Quiet::class, DeleteThing::class, PurgeThings::class, ShowTicket::class, WhoAmI::class]);

        // Cuando
        $listed = $this->list($useCases, self::OPERATOR);
        $byName = array_column($listed['body']['commands'], null, 'name');

        // Entonces
        $this->assertSame(200, $listed['status']);
        $this->assertSame(['thing:delete', 'things:purge', 'ticket:show', 'who:am-i'], array_keys($byName), 'ping is only MCP and thing:quiet only console: neither is in the catalog');
        $this->assertSame('no-store', $listed['response']->getHeaderLine('Cache-Control'));
        $delete = $byName['thing:delete'];
        $this->assertSame(['Deletes a thing', 'Things', false, true, true], [$delete['description'], $delete['group'], $delete['readOnly'], $delete['destructive'], $delete['idempotent']]);
        $this->assertSame('id', $delete['confirm']['field']);
        $this->assertStringContainsString('`id`', $delete['confirm']['hint']);
        $this->assertSame(['id', 'confirm'], $delete['input']['required']);
        $this->assertNull($delete['output']);
        $purge = $byName['things:purge'];
        $this->assertNull($purge['confirm']['field']);
        $this->assertSame('things:purge', $purge['confirm']['value'], 'Without a field, the use case name is what is typed');
        $ticket = $byName['ticket:show'];
        $this->assertNull($ticket['confirm']);
        $this->assertTrue($ticket['readOnly']);
        $this->assertSame('uri', $ticket['output']['properties']['link']['format']);
        $this->assertSame('cents', $ticket['output']['properties']['amount']['format']);
        $this->assertSame([], $byName['who:am-i']['input']['properties']);
    }

    public function test_dado_una_peticion_sin_credenciales_o_de_otro_origen_cuando_lista_entonces_no_ve_nada(): void
    {
        // Dado
        $useCases = $this->useCases([WhoAmI::class]);
        $catalog = new CatalogEndpoint($useCases->catalog(), $this->options());

        // Cuando
        $anonymous = $this->list($useCases, null);
        $foreign = $this->resolve($catalog(new ServerRequest('GET', 'http://localhost/commands', ['Authorization' => 'Bearer ' . self::AUDITOR, 'Origin' => 'https://evil.test']), []));
        $post = $this->resolve($catalog(new ServerRequest('POST', 'http://localhost/commands', ['Authorization' => 'Bearer ' . self::AUDITOR]), []));

        // Entonces
        $this->assertSame(401, $anonymous['status']);
        $this->assertStringNotContainsString('who:am-i', json_encode($anonymous['body'], JSON_THROW_ON_ERROR));
        $this->assertSame(403, $foreign->getStatusCode());
        $this->assertSame(405, $post->getStatusCode());
    }

    public function test_dado_un_principal_con_el_rol_en_la_consola_cuando_invoca_un_comando_con_roles_entonces_corre(): void
    {
        // Dado
        $useCases = $this->useCases([OpsReport::class]);

        // Cuando
        $exit = $this->console($useCases, new Principal(null, 'platform', ['auditor']), 'ops:report');

        // Entonces
        $this->assertSame(0, $exit);
        $this->assertSame(1, $this->calls->count);
    }

    private function console(UseCases $useCases, ?Principal $principal, string $command): int
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');

        return (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err, principal: $principal))->run(['bin/console', $command, '--json']);
    }
}
