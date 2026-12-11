<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Attribute\UseCase;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\DeleteThing;
use Cohete\Mcp\Tests\Support\Divide;
use Cohete\Mcp\Tests\Support\IssueTicket;
use Cohete\Mcp\Tests\Support\Ping;
use Cohete\Mcp\Tests\Support\Quiet;
use Cohete\Mcp\Tests\Support\SecretTicket;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\Transport\UseCaseDispatcher;
use Cohete\Mcp\UseCases;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Schema\Request\ListToolsRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;

use function React\Async\await;
use function React\Promise\resolve;

/** Exposing is opt-in; `group` for the dashboard; the output schema comes from the result class. */
final class ExposureAndOutputTest extends TestCase
{
    private function dispatcher(UseCases $useCases): UseCaseDispatcher
    {
        return McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions())->dispatcher;
    }

    /** @return array<string, array<string, mixed>> */
    private function tools(UseCases $useCases): array
    {
        $tools = [];
        foreach ($this->dispatcher($useCases)->handleToolList(new ListToolsRequest(1))->tools as $t) {
            $tools[$t->name] = json_decode(json_encode($t, JSON_THROW_ON_ERROR), true);
        }

        return $tools;
    }

    public function test_dado_un_caso_de_uso_que_no_dice_mcp_ni_http_cuando_se_lista_o_se_pide_entonces_solo_existe_en_la_consola(): void
    {
        // Dado
        $useCases = new UseCases(new ArrayContainer(), [Quiet::class, Ping::class]);
        $endpoint = new UseCaseEndpoint($useCases->catalog(), $useCases->runner(), new McpHttpOptions(new BearerTokenAuthenticator('exposure-token-0123456789')));

        // Cuando
        $listed = array_keys($this->tools($useCases));
        $http = $endpoint(new ServerRequest('POST', 'http://localhost/usecases/thing:quiet', ['Authorization' => 'Bearer exposure-token-0123456789'], '{}'), ['name' => 'thing:quiet']);
        $http = $http instanceof ResponseInterface ? $http : await($http);
        $definition = Definition::fromHandler(Quiet::class);

        // Entonces
        $this->assertSame(['ping'], $listed, 'Only the one that says mcp: true');
        $this->assertSame(404, $http->getStatusCode());
        $this->assertFalse($definition->mcp);
        $this->assertFalse($definition->http);
        $this->assertTrue($definition->console);
    }

    public function test_cuando_se_declara_un_grupo_entonces_la_definicion_lo_lleva_y_si_no_es_nulo(): void
    {
        // Cuando / Entonces
        $this->assertSame('Things', Definition::fromHandler(DeleteThing::class)->group);
        $this->assertNull(Definition::fromHandler(Divide::class)->group);
    }

    public function test_dado_una_clase_result_cuando_se_lee_la_definicion_entonces_el_esquema_de_salida_sale_de_ella_con_formatos(): void
    {
        // Cuando
        $schema = json_decode(json_encode(Definition::fromHandler(IssueTicket::class)->outputSchema, JSON_THROW_ON_ERROR), true);

        // Entonces
        $this->assertSame('object', $schema['type']);
        $this->assertSame(['id', 'link', 'issuedAt', 'amount', 'note', 'level', 'addresses'], $schema['required']);
        $p = $schema['properties'];
        $this->assertSame(['type' => 'string', 'description' => 'Where to see it', 'format' => 'uri'], $p['link']);
        $this->assertSame(['type' => 'string', 'format' => 'date-time'], $p['issuedAt']);
        $this->assertSame(['type' => 'integer', 'format' => 'cents'], $p['amount']);
        $this->assertSame(['string', 'null'], $p['note']['type']);
        $this->assertSame(['low', 'high'], $p['level']['enum']);
        $this->assertSame('array', $p['addresses']['type']);
        $this->assertSame(['street', 'city'], $p['addresses']['items']['required'], 'In an output every property is present');
    }

    public function test_dado_un_result_con_secreto_cuando_se_saca_el_esquema_entonces_el_secreto_no_esta_y_secrets_file_si(): void
    {
        // Cuando
        $schema = json_decode(json_encode(Definition::fromHandler(WithSecretResult::class)->outputSchema, JSON_THROW_ON_ERROR), true);

        // Entonces
        $this->assertSame(['id', 'secrets_file'], array_keys($schema['properties']));
        $this->assertSame(['id', 'secrets_file'], $schema['required']);
    }

    public function test_dado_un_caso_de_uso_sin_result_cuando_se_lee_entonces_no_tiene_esquema_de_salida(): void
    {
        $this->assertNull(Definition::fromHandler(Divide::class)->outputSchema);
    }

    public function test_cuando_se_lista_y_se_llama_por_mcp_entonces_lleva_output_schema_y_structured_content(): void
    {
        // Dado
        $useCases = new UseCases(new ArrayContainer(), [IssueTicket::class, DeleteThing::class]);

        // Cuando
        $tools = $this->tools($useCases);
        $ok = $this->dispatcher($useCases)->handleToolCall(new CallToolRequest(1, 'ticket_issue', ['id' => 't1']))->jsonSerialize();
        $invalid = $this->dispatcher($useCases)->handleToolCall(new CallToolRequest(2, 'ticket_issue', []))->jsonSerialize();

        // Entonces
        $this->assertSame('uri', $tools['ticket_issue']['outputSchema']['properties']['link']['format']);
        $this->assertArrayNotHasKey('outputSchema', $tools['thing_delete']);
        $this->assertSame('https://example.test/t/t1', $ok['structuredContent']['link']);
        $this->assertSame(1250, $ok['structuredContent']['amount']);
        $this->assertSame($ok['structuredContent'], json_decode($ok['content'][0]['text'], true), 'The text content is the same JSON, for older clients');
        $this->assertTrue($invalid['isError']);
        $this->assertArrayNotHasKey('structuredContent', $invalid);
    }

    public function test_dado_un_format_en_la_entrada_cuando_se_publica_el_esquema_de_entrada_entonces_lo_lleva(): void
    {
        // Cuando
        $schema = Definition::fromHandler(OpensLink::class)->input->jsonSchema();

        // Entonces
        $this->assertSame('uri', $schema['properties']->url['format']);
    }
}

#[UseCase(name: 'secret:ticket', result: SecretTicket::class)]
final class WithSecretResult
{
    public function __invoke(): PromiseInterface
    {
        return resolve(new SecretTicket('t1', 'c0de'));
    }
}

final readonly class LinkInput
{
    public function __construct(#[\Cohete\Mcp\Attribute\Field(format: \Cohete\Mcp\Schema\Format::URI)] public string $url)
    {
    }
}

#[UseCase(name: 'link:open')]
final class OpensLink
{
    public function __invoke(LinkInput $in): PromiseInterface
    {
        return resolve(null);
    }
}
