<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Mcp\BearerTokenAuthenticator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class BearerTokenAuthenticatorTest extends TestCase
{
    private const TOKEN = 'correct-horse-battery-staple';

    private function request(?string $authorization, string $query = ''): ServerRequest
    {
        return new ServerRequest('GET', 'http://localhost/mcp/sse' . $query, $authorization === null ? [] : ['Authorization' => $authorization]);
    }

    public function test_dado_el_token_correcto_cuando_se_autentica_entonces_pasa(): void
    {
        // Dado
        $auth = new BearerTokenAuthenticator(self::TOKEN);

        // Cuando
        $ok = $auth->authenticate($this->request('Bearer ' . self::TOKEN));

        // Entonces
        $this->assertTrue($ok);
    }

    public function test_cuando_el_token_es_incorrecto_falta_o_no_es_bearer_entonces_no_pasa(): void
    {
        // Dado
        $auth = new BearerTokenAuthenticator(self::TOKEN);

        // Cuando / Entonces
        $this->assertFalse($auth->authenticate($this->request('Bearer wrong-token-wrong-token')));
        $this->assertFalse($auth->authenticate($this->request(null)));
        $this->assertFalse($auth->authenticate($this->request('Basic ' . self::TOKEN)));
        $this->assertFalse($auth->authenticate($this->request('Bearer')));
        $this->assertFalse($auth->authenticate($this->request(null, '?token=' . self::TOKEN)), 'El token nunca se acepta por query string');
    }

    public function test_dado_varios_tokens_cuando_llega_cualquiera_de_ellos_entonces_pasa(): void
    {
        // Dado
        $auth = new BearerTokenAuthenticator([self::TOKEN, 'another-long-token-123']);

        // Cuando / Entonces
        $this->assertTrue($auth->authenticate($this->request('Bearer another-long-token-123')));
        $this->assertTrue($auth->authenticate($this->request('Bearer ' . self::TOKEN)));
    }

    public function test_cuando_no_hay_tokens_o_son_cortos_entonces_no_se_puede_construir(): void
    {
        // Cuando / Entonces
        foreach ([[], '', ['', ''], 'short'] as $tokens) {
            try {
                new BearerTokenAuthenticator($tokens);
                $this->fail('Debia negarse a construirse con ' . json_encode($tokens));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_dado_que_la_variable_de_entorno_no_existe_cuando_se_construye_desde_ella_entonces_falla_en_vez_de_arrancar_abierto(): void
    {
        // Dado
        putenv('COHETE_USECASE_TEST_TOKEN');

        // Cuando / Entonces
        $this->expectException(InvalidArgumentException::class);
        BearerTokenAuthenticator::fromEnv('COHETE_USECASE_TEST_TOKEN');
    }
}
