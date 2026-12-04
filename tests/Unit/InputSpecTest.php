<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Error\ValidationFailed;
use Cohete\UseCase\Schema\InputSpec;
use Cohete\UseCase\Tests\Support\Level;
use Cohete\UseCase\Tests\Support\ProfileInput;
use PHPUnit\Framework\TestCase;

final class InputSpecTest extends TestCase
{
    public function test_dado_un_dto_con_tipos_y_atributos_cuando_se_genera_el_esquema_entonces_trae_tipos_obligatorios_enums_y_descripciones(): void
    {
        // Dado
        $spec = InputSpec::forClass(ProfileInput::class);

        // Cuando
        $schema = $spec->jsonSchema();
        $props = (array) $schema['properties'];

        // Entonces
        $this->assertSame('object', $schema['type']);
        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(['name', 'age'], $schema['required']);
        $this->assertSame(['type' => 'string', 'description' => 'Full name', 'minLength' => 2, 'maxLength' => 10], $props['name']);
        $this->assertSame(['type' => 'integer', 'description' => 'Age in years', 'minimum' => 18, 'maximum' => 120], $props['age']);
        $this->assertSame(['type' => 'string', 'enum' => ['low', 'high'], 'default' => 'low'], $props['level']);
        $this->assertSame(['type' => 'boolean', 'default' => true], $props['active']);
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string'], 'default' => []], $props['tags']);
        $this->assertSame(['number', 'null'], $props['score']['type']);
        $this->assertSame(['object', 'null'], $props['address']['type']);
        $this->assertSame('Street and number', ((array) $props['address']['properties'])['street']['description']);
        $this->assertSame(['street'], $props['address']['required']);
    }

    public function test_dado_una_entrada_valida_cuando_se_mapea_entonces_devuelve_el_dto_tipado(): void
    {
        // Dado
        $spec = InputSpec::forClass(ProfileInput::class);

        // Cuando
        $dto = $spec->map(['name' => 'Ana', 'age' => 30, 'level' => 'high', 'address' => ['street' => 'Mayor 1'], 'tags' => ['a', 'b']]);

        // Entonces
        $this->assertInstanceOf(ProfileInput::class, $dto);
        $this->assertSame(Level::High, $dto->level);
        $this->assertTrue($dto->active);
        $this->assertSame('Mayor 1', $dto->address?->street);
        $this->assertSame(['a', 'b'], $dto->tags);
    }

    public function test_dado_una_entrada_con_varios_errores_cuando_se_mapea_entonces_los_devuelve_todos_con_su_campo(): void
    {
        // Dado
        $spec = InputSpec::forClass(ProfileInput::class);
        $entrada = ['name' => 'A', 'age' => 'treinta', 'level' => 'medium', 'address' => [], 'tags' => ['ok', 3], 'extra' => 1];

        // Cuando
        try {
            $spec->map($entrada);
            $this->fail('Debia fallar la validacion');
        } catch (ValidationFailed $e) {
            // Entonces
            $this->assertSame('At least 2 characters', $e->fields['name']);
            $this->assertStringStartsWith('Must be an integer', $e->fields['age']);
            $this->assertSame('Must be one of: low, high', $e->fields['level']);
            $this->assertSame('Required', $e->fields['address.street']);
            $this->assertStringStartsWith('Must be a string', $e->fields['tags.1']);
            $this->assertSame('Unknown field', $e->fields['extra']);
        }
    }

    public function test_cuando_faltan_los_campos_obligatorios_entonces_cada_uno_se_marca_como_required(): void
    {
        // Dado
        $spec = InputSpec::forClass(ProfileInput::class);

        // Cuando
        try {
            $spec->map([]);
            $this->fail('Debia fallar la validacion');
        } catch (ValidationFailed $e) {
            // Entonces
            $this->assertSame(['name' => 'Required', 'age' => 'Required'], $e->fields);
        }
    }

    public function test_dado_un_limite_numerico_cuando_se_supera_entonces_el_error_lo_dice(): void
    {
        // Dado
        $spec = InputSpec::forClass(ProfileInput::class);

        // Cuando
        try {
            $spec->map(['name' => 'Ana', 'age' => 17]);
            $this->fail('Debia fallar la validacion');
        } catch (ValidationFailed $e) {
            // Entonces
            $this->assertSame(['age' => 'Minimum 18'], $e->fields);
        }
    }
}
