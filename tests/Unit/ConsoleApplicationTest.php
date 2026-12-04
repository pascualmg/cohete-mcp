<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Console\ConsoleApplication;
use Cohete\UseCase\Error\RuleViolated;
use Cohete\UseCase\Tests\Support\ArrayContainer;
use Cohete\UseCase\Tests\Support\Boom;
use Cohete\UseCase\Tests\Support\CreateThing;
use Cohete\UseCase\Tests\Support\Divide;
use Cohete\UseCase\Tests\Support\FindThing;
use Cohete\UseCase\Tests\Support\OutOfStock;
use Cohete\UseCase\Tests\Support\Ping;
use Cohete\UseCase\Tests\Support\TakeStock;
use Cohete\UseCase\UseCases;
use PHPUnit\Framework\TestCase;

final class ConsoleApplicationTest extends TestCase
{
    /** @return array{int, string, string} exit code, stdout, stderr */
    private function exec(array $argv): array
    {
        $useCases = new UseCases(
            new ArrayContainer(),
            [Ping::class, Divide::class, FindThing::class, CreateThing::class, Boom::class, TakeStock::class],
            errorMapper: static fn (\Throwable $e) => $e instanceof OutOfStock ? new RuleViolated($e->getMessage(), [], 'out_of_stock') : null,
        );
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err))->run(['bin/console', ...$argv]);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function test_cuando_no_se_pasa_comando_entonces_lista_los_casos_de_uso_y_sale_con_cero(): void
    {
        // Cuando
        [$code, $out] = $this->exec([]);

        // Entonces
        $this->assertSame(0, $code);
        $this->assertStringContainsString('math:divide', $out);
        $this->assertStringContainsString('Divides a by b', $out);
        $this->assertStringContainsString('ping', $out);
    }

    public function test_dado_un_comando_cuando_se_pide_ayuda_entonces_las_opciones_salen_del_dto(): void
    {
        // Cuando
        [$code, $out] = $this->exec(['math:divide', '--help']);

        // Entonces
        $this->assertSame(0, $code);
        $this->assertStringContainsString('--a <int>', $out);
        $this->assertStringContainsString('(required)', $out);
        $this->assertStringContainsString('--json', $out);
    }

    public function test_dado_una_entrada_valida_cuando_se_ejecuta_con_json_entonces_stdout_es_json_y_sale_con_cero(): void
    {
        // Cuando
        [$code, $out, $err] = $this->exec(['math:divide', '--a', '10', '--b', '2', '--json']);

        // Entonces
        $this->assertSame(0, $code);
        $this->assertSame(['result' => 5], json_decode($out, true));
        $this->assertSame('', $err);
    }

    public function test_dado_un_caso_de_uso_sin_entrada_cuando_se_ejecuta_entonces_responde(): void
    {
        // Cuando
        [$code, $out] = $this->exec(['ping']);

        // Entonces
        $this->assertSame(0, $code);
        $this->assertSame("pong: true\n", $out);
    }

    public function test_cuando_la_validacion_falla_entonces_el_error_trae_su_campo_y_sale_con_dos(): void
    {
        // Cuando
        [$code, $out, $err] = $this->exec(['math:divide', '--a', 'diez']);

        // Entonces
        $this->assertSame(2, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('Error (validation)', $err);
        $this->assertStringContainsString('--a: Must be an integer', $err);
        $this->assertStringContainsString('--b: Required', $err);
    }

    public function test_cuando_una_regla_de_negocio_se_incumple_entonces_sale_con_cinco_y_el_json_lleva_codigo_y_datos(): void
    {
        // Cuando
        [$code, , $err] = $this->exec(['math:divide', '--a', '1', '--b', '0', '--json']);

        // Entonces
        $this->assertSame(5, $code);
        $this->assertSame(
            ['error' => ['kind' => 'rule_violated', 'message' => 'Cannot divide by zero', 'code' => 'division_by_zero', 'fields' => ['b' => 'Must not be zero'], 'data' => ['a' => 1]]],
            json_decode($err, true),
        );
    }

    public function test_cuando_algo_no_existe_o_hay_conflicto_entonces_salen_con_tres_y_cuatro(): void
    {
        // Cuando
        [$notFound] = $this->exec(['thing:find', '--id', 'x']);
        [$conflict, , $err] = $this->exec(['thing:create', '--id', 'x']);

        // Entonces
        $this->assertSame(3, $notFound);
        $this->assertSame(4, $conflict);
        $this->assertStringContainsString('--id: Taken', $err);
    }

    public function test_dado_una_excepcion_propia_de_la_app_cuando_hay_un_mapeador_entonces_se_traduce_a_su_familia(): void
    {
        // Cuando
        [$code, , $err] = $this->exec(['stock:take', '--json']);

        // Entonces
        $this->assertSame(5, $code);
        $this->assertStringContainsString('out_of_stock', $err);
    }

    public function test_cuando_hay_un_fallo_inesperado_entonces_sale_con_uno_y_no_filtra_el_mensaje_interno(): void
    {
        // Cuando
        [$code, $out, $err] = $this->exec(['boom']);

        // Entonces
        $this->assertSame(1, $code);
        $this->assertSame('', $out);
        $this->assertStringContainsString('Internal error', $err);
        $this->assertStringNotContainsString('SQLSTATE', $err);
        $this->assertStringNotContainsString('/srv/app', $err);
    }

    public function test_cuando_el_comando_no_existe_entonces_sale_con_dos_y_lista_los_disponibles(): void
    {
        // Cuando
        [$code, , $err] = $this->exec(['nada']);

        // Entonces
        $this->assertSame(2, $code);
        $this->assertStringContainsString("Unknown command 'nada'", $err);
        $this->assertStringContainsString('math:divide', $err);
    }
}
