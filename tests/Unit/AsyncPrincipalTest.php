<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Error\ValidationFailed;
use Cohete\Mcp\Examples\SessionCookieAuthenticator;
use Cohete\Mcp\Http\CatalogEndpoint;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\McpStreamableHttpHandler;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\Calls;
use Cohete\Mcp\Tests\Support\DeleteThing;
use Cohete\Mcp\Tests\Support\WhoAmI;
use Cohete\Mcp\Transport\Authenticator;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\FirstOfAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use Cohete\Mcp\UseCases;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use React\Http\Message\ServerRequest;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Async\await;

/**
 * Principals that take I/O to resolve (a session in a database): an Authenticator may answer with a promise, and the
 * console takes a Closure that the library resolves INSIDE its own `Loop::run()`.
 */
final class AsyncPrincipalTest extends TestCase
{
    private const TOKEN = 'operator-token-0123456789abcdef';

    /**
     * @param list<string> $args
     * @return array{exit: int, out: string, err: string}
     */
    private function console(UseCases $useCases, \Closure|Principal|null $principal, array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $exit = (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err, principal: $principal))->run(['bin/console', ...$args]);
        rewind($out);
        rewind($err);

        return ['exit' => $exit, 'out' => (string) stream_get_contents($out), 'err' => (string) stream_get_contents($err)];
    }

    /** A promise that only the running loop can settle, like a query on a pool. */
    private static function later(mixed $value): PromiseInterface
    {
        $deferred = new Deferred();
        Loop::addTimer(0.01, static fn () => $deferred->resolve($value));

        return $deferred->promise();
    }

    public function test_dado_un_closure_que_devuelve_una_promesa_cuando_corre_la_consola_entonces_se_resuelve_dentro_de_su_bucle_y_el_handler_recibe_el_principal(): void
    {
        // Dado
        $useCases = new UseCases(new ArrayContainer(), [WhoAmI::class]);
        $where = null;
        $resolve = static function () use (&$where): PromiseInterface {
            $where = \Fiber::getCurrent() !== null ? 'inside the loop, in a fiber' : 'outside';

            return self::later(new Principal('op-1', 'Ada', ['platform']));
        };

        // Cuando
        $console = $useCases->console(principal: $resolve);
        $calledWhenBuilt = $where;
        $run = $this->console($useCases, $resolve, ['who:am-i', '--json']);

        // Entonces
        $this->assertNull($calledWhenBuilt, 'Building the console does not resolve anything');
        $this->assertSame('inside the loop, in a fiber', $where);
        $this->assertSame(0, $run['exit'], $run['err']);
        $this->assertSame(['op-1', 'Ada', 'console'], array_values(array_intersect_key(json_decode($run['out'], true), ['id' => 1, 'name' => 1, 'channel' => 1])));
        $this->assertNotNull($console);
    }

    public function test_dado_un_closure_que_usa_await_cuando_corre_la_consola_entonces_vale_tambien(): void
    {
        // Dado
        $useCases = new UseCases(new ArrayContainer(), [WhoAmI::class]);

        // Cuando
        $run = $this->console($useCases, static fn (): ?Principal => await(self::later(new Principal('op-9', 'Grace'))), ['who:am-i', '--json']);

        // Entonces
        $this->assertSame(0, $run['exit'], $run['err']);
        $this->assertSame('op-9', json_decode($run['out'], true)['id']);
    }

    public function test_dado_un_closure_que_falla_cuando_corre_la_consola_entonces_sale_con_su_error_y_no_ejecuta_nada(): void
    {
        // Dado
        $calls = new Calls();
        $useCases = new UseCases(new ArrayContainer([Calls::class => $calls]), [DeleteThing::class]);
        $help = 0;

        // Cuando
        $unknown = $this->console($useCases, static fn (): PromiseInterface => \React\Promise\reject(new ValidationFailed('Unknown operator', ['operator' => 'Not registered'])), ['thing:delete', '--id', 'x', '--confirm', 'x']);
        $helped = $this->console($useCases, static function () use (&$help): ?Principal {
            $help++;

            return null;
        }, ['thing:delete', '--help']);

        // Entonces
        $this->assertSame(2, $unknown['exit']);
        $this->assertStringContainsString('Unknown operator', $unknown['err']);
        $this->assertSame(0, $calls->count);
        $this->assertSame(0, $helped['exit']);
        $this->assertSame(0, $help, '--help does not need to know who you are');
    }

    public function test_dado_ctrl_c_mientras_se_resuelve_el_principal_cuando_llega_despues_entonces_sale_con_130_y_no_ejecuta(): void
    {
        // Dado
        if (!function_exists('posix_kill') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('Needs pcntl and posix');
        }
        $calls = new Calls();
        $useCases = new UseCases(new ArrayContainer([Calls::class => $calls]), [DeleteThing::class]);
        $slow = new Deferred();
        Loop::addTimer(0.02, static fn () => posix_kill(getmypid(), SIGINT));

        // Cuando
        $run = $this->console($useCases, static fn (): PromiseInterface => $slow->promise(), ['thing:delete', '--id', 'x', '--confirm', 'x']);
        $slow->resolve(new Principal('op-1', 'Ada')); // the database answers, too late

        // Entonces
        $this->assertSame(130, $run['exit']);
        $this->assertSame(0, $calls->count, 'Cancelled before knowing who: it never runs');
    }

    public function test_dado_un_authenticator_asincrono_cuando_se_lista_se_ejecuta_o_se_abre_mcp_entonces_usa_su_principal(): void
    {
        // Dado
        $auth = new class () implements Authenticator {
            public function authenticate(ServerRequestInterface $request): PromiseInterface
            {
                $deferred = new Deferred();
                $ok = $request->getHeaderLine('Cookie') === 'sid=good';
                Loop::addTimer(0.005, static fn () => $deferred->resolve($ok ? new Principal('op-1', 'Ada') : null));

                return $deferred->promise();
            }
        };
        $options = new McpHttpOptions($auth);
        $useCases = new UseCases(new ArrayContainer(), [WhoAmI::class]);
        $catalog = new CatalogEndpoint($useCases->catalog(), $options);
        $endpoint = new UseCaseEndpoint($useCases->catalog(), $useCases->runner(), $options);
        $transport = new StreamableHttpTransport(new NullLogger());
        $server = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions());
        $server->bind($transport);
        $mcp = new McpStreamableHttpHandler($transport, $options);
        $resolve = static fn (mixed $r): ResponseInterface => $r instanceof ResponseInterface ? $r : await($r);

        // Cuando
        $listed = $resolve($catalog(new ServerRequest('GET', 'http://localhost/commands', ['Cookie' => 'sid=good']), []));
        $ran = $resolve($endpoint(new ServerRequest('POST', 'http://localhost/commands/who:am-i', ['Cookie' => 'sid=good'], '{}'), ['name' => 'who:am-i']));
        $refused = $resolve($endpoint(new ServerRequest('POST', 'http://localhost/commands/who:am-i', ['Cookie' => 'sid=bad'], '{}'), ['name' => 'who:am-i']));
        $init = $resolve($mcp(new ServerRequest('POST', 'http://localhost/mcp', ['Cookie' => 'sid=good', 'Accept' => 'application/json', 'Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-03-26', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
        ]], JSON_THROW_ON_ERROR)), []));
        $server->server->getSessionManager()->stopGcTimer();

        // Entonces
        $this->assertSame(['who:am-i'], array_column(json_decode((string) $listed->getBody(), true)['commands'], 'name'));
        $this->assertSame('op-1', json_decode((string) $ran->getBody(), true)['id']);
        $this->assertSame(401, $refused->getStatusCode());
        $this->assertSame(200, $init->getStatusCode());
        $this->assertSame('op-1', $transport->principalOf($init->getHeaderLine('Mcp-Session-Id'))?->id);
    }

    public function test_dado_bearer_y_cookie_cuando_se_combinan_entonces_vale_el_primero_que_reconoce_y_lo_sincrono_sigue_siendo_sincrono(): void
    {
        // Dado
        $sessions = ['s3ss10n-0123456789abcdef' => ['principal' => new Principal('op-2', 'Grace'), 'csrf' => 'csrf-0123456789']];
        $cookie = new SessionCookieAuthenticator('op_session', static fn (string $id): PromiseInterface => self::later($sessions[$id] ?? null), 'https://panel.test');
        $auth = new FirstOfAuthenticator(new BearerTokenAuthenticator([self::TOKEN => new Principal('op-1', 'Ada')]), $cookie);
        $get = static fn (array $headers): mixed => $auth->authenticate(new ServerRequest('GET', 'https://panel.test/commands', $headers));
        $post = static fn (array $headers): mixed => $auth->authenticate(new ServerRequest('POST', 'https://panel.test/commands/x', $headers, '{}'));
        $session = ['Cookie' => 'op_session=s3ss10n-0123456789abcdef'];
        $settle = static fn (mixed $answer): ?Principal => $answer instanceof PromiseInterface ? await($answer) : $answer;

        // Cuando
        $byBearer = $get(['Authorization' => 'Bearer ' . self::TOKEN]);
        $byCookie = $settle($get($session));
        $postWithCsrf = $settle($post([...$session, 'Origin' => 'https://panel.test', 'X-CSRF-Token' => 'csrf-0123456789']));
        $postWithoutCsrf = $settle($post([...$session, 'Origin' => 'https://panel.test']));
        $postFromElsewhere = $settle($post([...$session, 'Origin' => 'https://evil.test', 'X-CSRF-Token' => 'csrf-0123456789']));
        $unknownSession = $settle($get(['Cookie' => 'op_session=nope']));
        $nothing = $get([]);

        // Entonces
        $this->assertInstanceOf(Principal::class, $byBearer, 'A sync authenticator first in the chain answers synchronously');
        $this->assertSame('op-1', $byBearer->id);
        $this->assertSame('op-2', $byCookie?->id);
        $this->assertSame('op-2', $postWithCsrf?->id);
        $this->assertNull($postWithoutCsrf, 'A write with the session cookie needs the CSRF token');
        $this->assertNull($postFromElsewhere, 'and the exact Origin');
        $this->assertNull($unknownSession);
        $this->assertNull($settle($nothing));
    }
}
