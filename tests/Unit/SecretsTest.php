<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Console\ConsoleApplication;
use Cohete\UseCase\Definition;
use Cohete\UseCase\Error\RuleViolated;
use Cohete\UseCase\Runner\SecretsDestination;
use Cohete\UseCase\Tests\Support\ArrayContainer;
use Cohete\UseCase\Tests\Support\Calls;
use Cohete\UseCase\Tests\Support\Mint;
use Cohete\UseCase\Tests\Support\MintThatFails;
use Cohete\UseCase\UseCases;
use PHPUnit\Framework\TestCase;

use function React\Async\await;

final class SecretsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cohete-usecase-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    private function useCases(Calls $calls, ?SecretsDestination $secrets = null): UseCases
    {
        return new UseCases(new ArrayContainer([Calls::class => $calls]), [Mint::class, MintThatFails::class], secrets: $secrets);
    }

    public function test_dado_un_resultado_con_secreto_cuando_se_ejecuta_por_consola_entonces_el_secreto_va_al_fichero_0600_y_no_sale_por_stdout(): void
    {
        // Dado
        $file = $this->dir . '/token.txt';
        $useCases = $this->useCases(new Calls());
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $app = new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err);

        // Cuando
        $code = $app->run(['bin/console', 'vault:mint', '--name', 'main', '--secrets-file', $file, '--json']);
        rewind($out);
        rewind($err);
        $stdout = (string) stream_get_contents($out) . (string) stream_get_contents($err);

        // Entonces
        $this->assertSame(0, $code);
        $token = trim((string) file_get_contents($file));
        $this->assertStringStartsWith('tok_', $token);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $this->assertStringNotContainsString($token, $stdout);
        $payload = json_decode($stdout, true);
        $this->assertSame('main', $payload['name']);
        $this->assertArrayNotHasKey('token', $payload);
        $this->assertSame(realpath($file), $payload['secrets_file']);
    }

    public function test_dado_que_el_fichero_de_secretos_existe_cuando_se_ejecuta_entonces_no_se_pisa_y_el_caso_de_uso_no_corre(): void
    {
        // Dado
        mkdir($this->dir, 0700);
        $file = $this->dir . '/token.txt';
        file_put_contents($file, "old\n");
        $calls = new Calls();
        $useCases = $this->useCases($calls);

        // Cuando
        $code = $this->exitOf($useCases, ['vault:mint', '--name', 'main', '--secrets-file', $file]);

        // Entonces
        $this->assertSame(4, $code);
        $this->assertSame("old\n", file_get_contents($file));
        $this->assertSame(0, $calls->count);
    }

    public function test_dado_un_caso_de_uso_que_produce_secretos_cuando_no_hay_destino_entonces_falla_antes_de_ejecutar(): void
    {
        // Dado
        $calls = new Calls();
        $useCases = $this->useCases($calls);

        // Cuando
        $code = $this->exitOf($useCases, ['vault:mint', '--name', 'main']);

        // Entonces
        $this->assertSame(5, $code);
        $this->assertSame(0, $calls->count);
    }

    public function test_dado_que_el_caso_de_uso_falla_cuando_ya_se_reservo_el_fichero_entonces_se_borra(): void
    {
        // Dado
        $file = $this->dir . '/token.txt';
        $useCases = $this->useCases(new Calls());

        // Cuando
        $code = $this->exitOf($useCases, ['vault:mint-fail', '--name', 'main', '--secrets-file', $file]);

        // Entonces
        $this->assertSame(5, $code);
        $this->assertFileDoesNotExist($file);
    }

    public function test_dado_un_destino_configurado_cuando_se_ejecuta_sin_opcion_entonces_usa_el_destino_y_la_salida_no_trae_el_secreto(): void
    {
        // Dado
        $useCases = $this->useCases(new Calls(), SecretsDestination::inDirectory($this->dir));
        $definition = Definition::fromHandler(Mint::class);

        // Cuando
        $outcome = await($useCases->runner()->run($definition, ['name' => 'main']));

        // Entonces
        $this->assertNotNull($outcome->secretsFile);
        $this->assertStringStartsWith($this->dir, $outcome->secretsFile);
        $token = trim((string) file_get_contents($outcome->secretsFile));
        $this->assertStringNotContainsString($token, json_encode($outcome->toPayload(), JSON_THROW_ON_ERROR));
        $this->assertSame('main', $outcome->data['name']);
    }

    public function test_dado_que_no_hay_destino_cuando_falla_entonces_el_error_es_una_regla_incumplida_con_codigo_estable(): void
    {
        // Dado
        $useCases = $this->useCases(new Calls());

        // Cuando
        try {
            await($useCases->runner()->run(Definition::fromHandler(Mint::class), ['name' => 'main']));
            $this->fail('Debia rechazarse');
        } catch (RuleViolated $e) {
            // Entonces
            $this->assertSame('secrets_destination_missing', $e->errorCode);
        }
    }

    /** @param list<string> $args */
    private function exitOf(UseCases $useCases, array $args): int
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');

        return (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err))->run(['bin/console', ...$args]);
    }
}
