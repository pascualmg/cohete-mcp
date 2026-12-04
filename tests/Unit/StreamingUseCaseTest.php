<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Error\Cancelled;
use Cohete\Mcp\Error\Conflict;
use Cohete\Mcp\Runner\SecretsDestination;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\Calls;
use Cohete\Mcp\Tests\Support\FailsInTheMiddle;
use Cohete\Mcp\Tests\Support\OutOfStock;
use Cohete\Mcp\Tests\Support\Steps;
use Cohete\Mcp\Tests\Support\StreamsSecrets;
use Cohete\Mcp\Tests\Support\Ticker;
use Cohete\Mcp\UseCases;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;

use function React\Async\await;

/** Use cases that return an Observable: values streamed as they come, the last one is the result, cancelling unsubscribes. */
final class StreamingUseCaseTest extends TestCase
{
    private Calls $calls;
    private string $dir;

    protected function setUp(): void
    {
        $this->calls = new Calls();
        $this->dir = sys_get_temp_dir() . '/cohete-mcp-stream-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
    }

    private function useCases(?SecretsDestination $secrets = null): UseCases
    {
        return new UseCases(
            new ArrayContainer([Calls::class => $this->calls]),
            [Ticker::class, Steps::class, FailsInTheMiddle::class, StreamsSecrets::class],
            errorMapper: static fn (\Throwable $e) => $e instanceof OutOfStock ? new Conflict($e->getMessage(), [], 'out_of_stock') : null,
            secrets: $secrets,
        );
    }

    private function pause(float $seconds): void
    {
        $d = new Deferred();
        Loop::addTimer($seconds, static fn () => $d->resolve(null));
        await($d->promise());
    }

    /** @return array{int, string, string} */
    private function console(array $args): array
    {
        $u = $this->useCases();
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new ConsoleApplication($u->catalog(), $u->runner(), 'bin/console', $out, $err))->run(['bin/console', ...$args]);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function test_dado_un_caso_que_emite_tres_progresos_y_un_resultado_cuando_se_ejecuta_entonces_cada_valor_sale_al_emitirse_y_el_resultado_es_el_ultimo(): void
    {
        // Dado
        $items = [];
        $useCases = $this->useCases();

        // Cuando
        $execution = $useCases->runner()->start(Definition::fromHandler(Steps::class), [], null, function (mixed $data, int $i) use (&$items): void {
            $items[] = [$i, $data];
        });
        $outcome = await($execution->outcome);

        // Entonces
        $this->assertSame(
            [
                [0, ['progress' => 1, 'total' => 3, 'message' => 'step 1']],
                [1, ['progress' => 2, 'total' => 3, 'message' => 'step 2']],
                [2, ['progress' => 3, 'total' => 3, 'message' => 'step 3']],
                [3, ['done' => true]],
            ],
            $items,
        );
        $this->assertSame(['done' => true], $outcome->data, 'El resultado es el ultimo valor');
        $this->assertTrue($outcome->streamed);
    }

    public function test_dado_un_caso_en_marcha_cuando_se_cancela_entonces_se_desuscribe_y_el_productor_deja_de_emitir(): void
    {
        // Dado
        $execution = $this->useCases()->runner()->start(Definition::fromHandler(Ticker::class), [], null, static fn () => null);
        $this->pause(0.08);
        $this->assertGreaterThan(0, $this->calls->count, 'El productor estaba emitiendo');

        // Cuando
        $execution->cancel();
        $emittedAtCancel = $this->calls->count;
        $this->pause(0.15);

        // Entonces
        $this->assertSame($emittedAtCancel, $this->calls->count, 'Tras cancelar, el productor no emite mas');
        try {
            await($execution->outcome);
            $this->fail('El resultado debia rechazarse con Cancelled');
        } catch (Cancelled $e) {
            $this->assertSame('cancelled', $e->kind()->value);
        }
    }

    public function test_dado_un_caso_ya_terminado_cuando_se_cancela_entonces_no_pasa_nada(): void
    {
        // Dado
        $execution = $this->useCases()->runner()->start(Definition::fromHandler(Steps::class), []);
        $outcome = await($execution->outcome);

        // Cuando
        $execution->cancel();

        // Entonces
        $this->assertSame(['done' => true], $outcome->data);
        $this->assertSame(['done' => true], await($execution->outcome)->data);
    }

    public function test_dado_un_error_a_mitad_del_stream_cuando_se_ejecuta_entonces_los_valores_previos_ya_salieron_y_el_error_pasa_por_el_mapeador(): void
    {
        // Dado
        $items = [];
        $execution = $this->useCases()->runner()->start(Definition::fromHandler(FailsInTheMiddle::class), [], null, function (mixed $d) use (&$items): void {
            $items[] = $d;
        });

        // Cuando
        try {
            await($execution->outcome);
            $this->fail('Debia rechazarse');
        } catch (Conflict $e) {
            // Entonces
            $this->assertSame([['n' => 1], ['n' => 2]], $items);
            $this->assertSame('out_of_stock', $e->errorCode);
        }
    }

    public function test_dado_un_stream_con_secretos_cuando_se_ejecuta_entonces_los_intermedios_salen_sin_secreto_y_solo_el_ultimo_va_al_fichero(): void
    {
        // Dado
        $items = [];
        $useCases = $this->useCases(SecretsDestination::inDirectory($this->dir));

        // Cuando
        $outcome = await($useCases->runner()->start(Definition::fromHandler(StreamsSecrets::class), [], null, function (mixed $d) use (&$items): void {
            $items[] = $d;
        })->outcome);

        // Entonces
        $this->assertSame([['name' => 'item-1'], ['name' => 'item-2']], $items);
        $this->assertSame(['name' => 'item-2'], $outcome->data);
        $this->assertSame("tok_2\n", file_get_contents((string) $outcome->secretsFile));
        $this->assertSame('0600', substr(sprintf('%o', fileperms((string) $outcome->secretsFile)), -4));
        $this->assertStringNotContainsString('tok_', json_encode([$items, $outcome->toPayload()], JSON_THROW_ON_ERROR));
    }

    public function test_dado_un_stream_con_secretos_que_falla_cuando_no_llega_al_final_entonces_no_queda_fichero(): void
    {
        // Dado
        $useCases = $this->useCases(SecretsDestination::inDirectory($this->dir));
        $execution = $useCases->runner()->start(Definition::fromHandler(StreamsSecrets::class), []);
        $execution->outcome->then(null, static fn () => null);
        $this->pause(0.001);

        // Cuando
        $execution->cancel();

        // Entonces
        $this->assertSame([], glob($this->dir . '/*') ?: [], 'Cancelado: ni rastro del fichero de secretos');
    }

    /** In its own process: the console runs the global loop to completion, which cannot share a process with react/async's `await()` scheduler. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_dado_un_caso_en_streaming_cuando_se_ejecuta_por_consola_entonces_sale_una_linea_por_valor_y_con_json_es_ndjson(): void
    {
        // Cuando
        [$code, $out] = $this->console(['stream:steps', '--json']);
        [$codeText, $text] = $this->console(['stream:steps']);

        // Entonces
        $this->assertSame(0, $code);
        $lines = array_map(static fn ($l) => json_decode($l, true), explode("\n", trim($out)));
        $this->assertCount(4, $lines);
        $this->assertSame(['progress' => 1, 'total' => 3, 'message' => 'step 1'], $lines[0]);
        $this->assertSame(['done' => true], $lines[3], 'El ultimo valor es el resultado y no se repite');
        $this->assertSame(0, $codeText);
        $this->assertSame(4, count(explode("\n", trim($text))));
    }

    /** In its own process: the console runs the global loop to completion, which cannot share a process with react/async's `await()` scheduler. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_dado_un_error_a_mitad_del_stream_cuando_se_ejecuta_por_consola_entonces_salen_los_anteriores_y_el_codigo_es_el_del_error(): void
    {
        // Cuando
        [$code, $out, $err] = $this->console(['stream:fails', '--json']);

        // Entonces
        $this->assertSame(4, $code);
        $this->assertSame(['{"n":1}', '{"n":2}'], explode("\n", trim($out)));
        $this->assertSame('conflict', json_decode($err, true)['error']['kind']);
    }

    public function test_dado_un_caso_de_uso_en_streaming_cuando_falla_la_validacion_entonces_ni_se_suscribe(): void
    {
        // Cuando
        [$code, $out] = $this->console(['stream:ticker', '--max', 'muchos']);

        // Entonces
        $this->assertSame(2, $code);
        $this->assertSame('', $out);
        $this->assertSame(0, $this->calls->count);
    }
}
