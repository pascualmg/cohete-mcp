<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Console\ArgumentParser;
use Cohete\UseCase\Definition;
use Cohete\UseCase\Error\ValidationFailed;
use Cohete\UseCase\Tests\Support\Mint;
use Cohete\UseCase\Tests\Support\SaveProfile;
use PHPUnit\Framework\TestCase;

final class ArgumentParserTest extends TestCase
{
    public function test_dado_opciones_en_texto_cuando_se_parsean_entonces_se_convierten_al_tipo_del_dto(): void
    {
        // Dado
        $definition = Definition::fromHandler(SaveProfile::class);
        $args = ['--name', 'Ana', '--age=30', '--level', 'high', '--no-active', '--tags', 'a,b', '--tags', 'c', '--score', '1.5', '--address', '{"street":"Mayor 1"}', '--json'];

        // Cuando
        $parsed = (new ArgumentParser())->parse($definition, $args);

        // Entonces
        $this->assertSame(
            ['name' => 'Ana', 'age' => 30, 'level' => 'high', 'active' => false, 'tags' => ['a', 'b', 'c'], 'score' => 1.5, 'address' => ['street' => 'Mayor 1']],
            $parsed['input'],
        );
        $this->assertTrue($parsed['json']);
    }

    public function test_cuando_hay_una_opcion_desconocida_o_sin_valor_entonces_falla_con_el_nombre_de_la_opcion(): void
    {
        // Dado
        $definition = Definition::fromHandler(SaveProfile::class);

        // Cuando
        try {
            (new ArgumentParser())->parse($definition, ['--nope', 'x', '--name']);
            $this->fail('Debia fallar');
        } catch (ValidationFailed $e) {
            // Entonces
            $this->assertSame(['--nope' => 'Unknown option', '--name' => 'Needs a value'], $e->fields);
        }
    }

    public function test_dado_un_campo_secreto_cuando_se_pasa_en_linea_entonces_se_rechaza_y_se_pide_el_fichero(): void
    {
        // Dado
        $definition = Definition::fromHandler(Mint::class);

        // Cuando
        try {
            (new ArgumentParser())->parse($definition, ['--name', 'x', '--passphrase', 'hunter2']);
            $this->fail('Debia fallar');
        } catch (ValidationFailed $e) {
            // Entonces
            $this->assertStringContainsString('--passphrase-file', $e->fields['--passphrase']);
            $this->assertStringNotContainsString('hunter2', json_encode($e->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    public function test_dado_un_campo_secreto_cuando_se_pasa_por_fichero_entonces_se_lee_la_primera_linea(): void
    {
        // Dado
        $file = tempnam(sys_get_temp_dir(), 'pw');
        file_put_contents($file, "hunter2\n");
        $definition = Definition::fromHandler(Mint::class);

        // Cuando
        $parsed = (new ArgumentParser())->parse($definition, ['--name', 'x', '--passphrase-file', $file]);
        unlink($file);

        // Entonces
        $this->assertSame(['name' => 'x', 'passphrase' => 'hunter2'], $parsed['input']);
    }
}
