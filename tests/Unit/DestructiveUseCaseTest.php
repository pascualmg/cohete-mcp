<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Attribute\UseCase;
use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\Calls;
use Cohete\Mcp\Tests\Support\DeleteThing;
use Cohete\Mcp\Tests\Support\Divide;
use Cohete\Mcp\Tests\Support\IdInput;
use Cohete\Mcp\Tests\Support\Ping;
use Cohete\Mcp\Tests\Support\PurgeThings;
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

/** `destructive: true, confirm: '<field>'`: the server demands the confirmation, in every channel, before running anything. */
final class DestructiveUseCaseTest extends TestCase
{
    private const TOKEN = 'destructive-test-token-0123456789';

    private Calls $calls;
    private UseCases $useCases;

    protected function setUp(): void
    {
        $this->calls = new Calls();
        $this->useCases = new UseCases(new ArrayContainer([Calls::class => $this->calls]), [DeleteThing::class, PurgeThings::class, Ping::class, Divide::class]);
    }

    /** @return array{int, array<string, mixed>|null, array<string, mixed>|null} exit code, stdout and stderr as JSON */
    private function console(string ...$args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new ConsoleApplication($this->useCases->catalog(), $this->useCases->runner(), 'bin/console', $out, $err))->run(['bin/console', ...$args, '--json']);
        rewind($out);
        rewind($err);

        return [$code, json_decode((string) stream_get_contents($out), true), json_decode((string) stream_get_contents($err), true)];
    }

    private function dispatcher(): UseCaseDispatcher
    {
        return McpServerFactory::create($this->useCases->catalog(), $this->useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions())->dispatcher;
    }

    /** @param array<string, mixed> $body @return array{int, array<string, mixed>} */
    private function http(string $name, array $body): array
    {
        $endpoint = new UseCaseEndpoint($this->useCases->catalog(), $this->useCases->runner(), new McpHttpOptions(new BearerTokenAuthenticator(self::TOKEN)));
        $response = $endpoint(new ServerRequest('POST', "http://localhost/usecases/$name", ['Authorization' => 'Bearer ' . self::TOKEN], json_encode((object) $body, JSON_THROW_ON_ERROR)), ['name' => $name]);
        $response = $response instanceof ResponseInterface ? $response : await($response);
        \assert($response instanceof ResponseInterface);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return array<string, mixed> */
    private function mcp(string $tool, array $arguments): array
    {
        $result = $this->dispatcher()->handleToolCall(new CallToolRequest(1, $tool, $arguments));

        return ['isError' => $result->isError, ...json_decode($result->content[0]->text, true)];
    }

    public function test_dado_un_comando_destructivo_sin_confirmar_cuando_se_invoca_por_consola_mcp_o_http_entonces_validation_failed(): void
    {
        // Cuando
        [$exit, , $consoleError] = $this->console('thing:delete', '--id', 'x1');
        $byMcp = $this->mcp('thing_delete', ['id' => 'x1']);
        [$status, $byHttp] = $this->http('thing:delete', ['id' => 'x1']);

        // Entonces
        $this->assertSame(2, $exit);
        $this->assertSame('validation', $consoleError['error']['kind']);
        $this->assertArrayHasKey('confirm', $consoleError['error']['fields']);
        $this->assertTrue($byMcp['isError']);
        $this->assertSame('validation', $byMcp['error']['kind']);
        $this->assertArrayHasKey('confirm', $byMcp['error']['fields']);
        $this->assertSame(400, $status);
        $this->assertArrayHasKey('confirm', $byHttp['error']['fields']);
        $this->assertSame(0, $this->calls->count, 'Nothing ran');
    }

    public function test_dado_una_confirmacion_que_no_coincide_cuando_se_invoca_por_cualquier_canal_entonces_validation_failed_y_no_se_ejecuta(): void
    {
        // Cuando
        [$exit] = $this->console('thing:delete', '--id', 'x1', '--confirm', 'x2');
        $byMcp = $this->mcp('thing_delete', ['id' => 'x1', 'confirm' => 'x2']);
        [$status] = $this->http('thing:delete', ['id' => 'x1', 'confirm' => 'X1']);

        // Entonces
        $this->assertSame(2, $exit);
        $this->assertSame('validation', $byMcp['error']['kind']);
        $this->assertSame(400, $status);
        $this->assertSame(0, $this->calls->count);
    }

    public function test_dado_la_confirmacion_correcta_cuando_se_invoca_por_cada_canal_entonces_se_ejecuta(): void
    {
        // Cuando
        [$exit, $out] = $this->console('thing:delete', '--id', 'x1', '--confirm', 'x1');
        $byMcp = $this->mcp('thing_delete', ['id' => 'x1', 'confirm' => 'x1']);
        [$status, $byHttp] = $this->http('thing:delete', ['id' => 'x1', 'confirm' => 'x1']);

        // Entonces
        $this->assertSame(0, $exit);
        $this->assertSame('x1', $out['deleted']);
        $this->assertFalse($byMcp['isError']);
        $this->assertSame(200, $status);
        $this->assertSame('x1', $byHttp['deleted']);
        $this->assertSame(3, $this->calls->count);
    }

    public function test_dado_un_destructivo_sin_campo_que_confirmar_cuando_se_invoca_entonces_se_confirma_con_su_propio_nombre(): void
    {
        // Cuando
        [$without] = $this->console('things:purge');
        [$with] = $this->console('things:purge', '--confirm', 'things:purge');

        // Entonces
        $this->assertSame(2, $without);
        $this->assertSame(0, $with);
        $this->assertSame(1, $this->calls->count);
    }

    public function test_dado_un_comando_no_destructivo_cuando_llega_un_confirm_entonces_es_un_campo_desconocido(): void
    {
        // Cuando
        $byMcp = $this->mcp('ping', ['confirm' => 'ping']);

        // Entonces
        $this->assertTrue($byMcp['isError']);
        $this->assertSame('Unknown field', $byMcp['error']['fields']['confirm']);
    }

    public function test_cuando_se_listan_las_tools_entonces_el_destructivo_lleva_sus_pistas_y_confirm_obligatorio_en_el_esquema(): void
    {
        // Cuando
        $tools = [];
        foreach ($this->dispatcher()->handleToolList(new ListToolsRequest(1))->tools as $t) {
            $tools[$t->name] = $t->toArray();
        }

        // Entonces
        $delete = $tools['thing_delete'];
        $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true], $delete['annotations']);
        $this->assertContains('confirm', $delete['inputSchema']['required']);
        $this->assertSame('string', $delete['inputSchema']['properties']->confirm['type']);
        $this->assertStringContainsString('id', $delete['inputSchema']['properties']->confirm['description']);
        $this->assertSame(['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false], $tools['math_divide']['annotations']);
        $this->assertSame(['readOnlyHint' => true], $tools['ping']['annotations']);
    }

    public function test_dado_un_destructivo_cuando_se_pide_ayuda_en_consola_entonces_dice_que_hay_que_confirmar(): void
    {
        // Cuando
        $out = fopen('php://memory', 'w+');
        (new ConsoleApplication($this->useCases->catalog(), $this->useCases->runner(), 'bin/console', $out))->run(['bin/console', 'thing:delete', '--help']);
        rewind($out);
        $help = (string) stream_get_contents($out);

        // Entonces
        $this->assertStringContainsString('--confirm <string>', $help);
        $this->assertStringContainsString('the value of --id', $help);
    }

    public function test_dado_una_declaracion_incoherente_cuando_se_registra_entonces_falla_al_arrancar(): void
    {
        // Cuando / Entonces
        foreach ([ConfirmsUnknownField::class, ConfirmsWithoutDestructive::class, ReadOnlyAndDestructive::class, HasAConfirmField::class] as $handler) {
            try {
                Definition::fromHandler($handler);
                $this->fail("$handler should have been refused");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_dado_un_principal_cuando_se_ejecuta_un_destructivo_confirmado_entonces_el_handler_sabe_quien_fue(): void
    {
        // Cuando
        $out = fopen('php://memory', 'w+');
        (new ConsoleApplication($this->useCases->catalog(), $this->useCases->runner(), 'bin/console', $out, principal: new Principal('op-1', 'Ada')))->run(['bin/console', 'thing:delete', '--id', 'x1', '--confirm', 'x1', '--json']);
        rewind($out);

        // Entonces
        $this->assertSame(['deleted' => 'x1', 'by' => 'Ada'], json_decode((string) stream_get_contents($out), true));
    }
}

#[UseCase(name: 'bad:unknown-field', destructive: true, confirm: 'slug')]
final class ConfirmsUnknownField
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(null);
    }
}

#[UseCase(name: 'bad:not-destructive', confirm: 'id')]
final class ConfirmsWithoutDestructive
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(null);
    }
}

#[UseCase(name: 'bad:both', readOnly: true, destructive: true, confirm: 'id')]
final class ReadOnlyAndDestructive
{
    public function __invoke(IdInput $in): PromiseInterface
    {
        return resolve(null);
    }
}

final readonly class ConfirmInput
{
    public function __construct(public string $confirm)
    {
    }
}

#[UseCase(name: 'bad:confirm-field', destructive: true)]
final class HasAConfirmField
{
    public function __invoke(ConfirmInput $in): PromiseInterface
    {
        return resolve(null);
    }
}
