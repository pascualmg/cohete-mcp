<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Channel;
use Cohete\Mcp\Console\ConsoleApplication;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Http\McpHttpOptions;
use Cohete\Mcp\Http\UseCaseEndpoint;
use Cohete\Mcp\InvocationResult;
use Cohete\Mcp\OnInvoke;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Runner\SecretsDestination;
use Cohete\Mcp\Tests\Support\ArrayContainer;
use Cohete\Mcp\Tests\Support\Calls;
use Cohete\Mcp\Tests\Support\DeleteThing;
use Cohete\Mcp\Tests\Support\IssueLink;
use Cohete\Mcp\Tests\Support\OneTimeLink;
use Cohete\Mcp\Tests\Support\OpsReport;
use Cohete\Mcp\Tests\Support\SignIn;
use Cohete\Mcp\Tests\Support\Ticker;
use Cohete\Mcp\Transport\BearerTokenAuthenticator;
use Cohete\Mcp\Transport\McpOptions;
use Cohete\Mcp\Transport\McpServerFactory;
use Cohete\Mcp\UseCases;
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Server\Exception\McpServerException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use React\Http\Message\ServerRequest;

use function React\Async\await;

/** The `OnInvoke` hook: who tried what, through which channel and how it ended. It never sees secrets. */
final class OnInvokeTest extends TestCase
{
    private const TOKEN = 'operator-token-0123456789abcdef';
    private const PASSWORD = 'hunter2-very-secret';
    private const EMAIL = 'ada@private.test';
    private const PHONE = '+34600111222';

    /** @var list<array{definition: Definition, principal: ?Principal, channel: Channel, result: InvocationResult}> */
    private array $seen = [];
    private Calls $calls;

    protected function setUp(): void
    {
        $this->seen = [];
        $this->calls = new Calls();
    }

    private function hook(): OnInvoke
    {
        $seen = &$this->seen;

        return new class ($seen) implements OnInvoke {
            /** @param list<array<string, mixed>> $seen */
            public function __construct(private array &$seen)
            {
            }

            public function __invoke(Definition $definition, ?Principal $principal, Channel $channel, InvocationResult $result): void
            {
                $this->seen[] = ['definition' => $definition, 'principal' => $principal, 'channel' => $channel, 'result' => $result];
            }
        };
    }

    /** @param list<class-string> $handlers */
    private function useCases(array $handlers, ?OnInvoke $hook = null, ?\Psr\Log\LoggerInterface $logger = null): UseCases
    {
        return new UseCases(
            new ArrayContainer([Calls::class => $this->calls]),
            $handlers,
            secrets: SecretsDestination::inDirectory(sys_get_temp_dir()),
            logger: $logger ?? new NullLogger(),
            onInvoke: $hook ?? $this->hook(),
        );
    }

    private function http(UseCases $useCases, string $name, mixed $body): ResponseInterface
    {
        $endpoint = new UseCaseEndpoint($useCases->catalog(), $useCases->runner(), new McpHttpOptions(new BearerTokenAuthenticator([self::TOKEN => new Principal('op-1', 'Ada', ['platform'])])));
        $response = $endpoint(new ServerRequest('POST', "http://localhost/commands/$name", ['Authorization' => 'Bearer ' . self::TOKEN], json_encode($body, JSON_THROW_ON_ERROR)), ['name' => $name]);

        return $response instanceof ResponseInterface ? $response : await($response);
    }

    /** @param list<string> $args */
    private function console(UseCases $useCases, array $args, ?Principal $principal = null): int
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');

        return (new ConsoleApplication($useCases->catalog(), $useCases->runner(), 'bin/console', $out, $err, principal: $principal))->run(['bin/console', ...$args, '--json']);
    }

    public function test_cuando_se_invoca_con_un_secret_entonces_el_gancho_no_lo_recibe(): void
    {
        // Dado
        $useCases = $this->useCases([SignIn::class]);
        $file = tempnam(sys_get_temp_dir(), 'pw');
        file_put_contents($file, self::PASSWORD . "\n");
        $input = ['name' => 'ada', 'email' => self::EMAIL, 'password' => self::PASSWORD, 'contact' => ['city' => 'Madrid', 'phone' => self::PHONE], 'extra' => self::PASSWORD];
        $mcp = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(), new Principal('op-1', 'Ada'))->dispatcher;

        // Cuando
        $this->http($useCases, 'account:sign-in', array_diff_key($input, ['extra' => 1]));
        $mcp->handleToolCall(new CallToolRequest(1, 'account_sign-in', array_diff_key($input, ['extra' => 1])));
        $this->console($useCases, ['account:sign-in', '--name', 'ada', '--email', self::EMAIL, '--password-file', $file, '--contact', json_encode($input['contact'], JSON_THROW_ON_ERROR)]);
        $this->http($useCases, 'account:sign-in', $input); // an unknown field: rejected, and the unknown field is not passed on
        unlink($file);

        // Entonces
        $this->assertSame([Channel::Http, Channel::Mcp, Channel::Console, Channel::Http], array_map(static fn (array $s) => $s['channel'], $this->seen));
        $this->assertSame(['ok', 'ok', 'ok', 'rejected'], array_map(static fn (array $s) => $s['result']->status->value, $this->seen));
        foreach ($this->seen as $s) {
            $everything = serialize($s['result']) . json_encode($s['result']->input, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(self::PASSWORD, $everything);
            $this->assertStringNotContainsString(self::EMAIL, $everything);
            $this->assertStringNotContainsString(self::PHONE, $everything);
            $this->assertSame(['name' => 'ada', 'contact' => ['city' => 'Madrid']], $s['result']->input, 'Only the declared, non-sensitive fields');
            $this->assertSame('account:sign-in', $s['definition']->name);
        }
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($this->seen[3]['result']->error, JSON_THROW_ON_ERROR));
    }

    public function test_dado_lo_rechazado_y_lo_fallido_cuando_se_invoca_entonces_el_gancho_salta_con_su_estado(): void
    {
        // Dado
        $useCases = $this->useCases([SignIn::class, DeleteThing::class, OpsReport::class]);

        // Cuando
        $this->http($useCases, 'account:sign-in', ['name' => 'ada']);                           // invalid: email missing
        $this->http($useCases, 'thing:delete', ['id' => 'x']);                                  // destructive without confirm
        $this->http($useCases, 'ops:report', []);                                               // without the role
        $this->http($useCases, 'account:sign-in', ['name' => 'ghost', 'email' => self::EMAIL]); // the use case fails
        $this->http($useCases, 'thing:delete', ['id' => 'x', 'confirm' => 'x']);                // ok

        // Entonces
        $this->assertSame(
            [['account:sign-in', 'rejected', 'validation'], ['thing:delete', 'rejected', 'validation'], ['ops:report', 'rejected', 'not_found'], ['account:sign-in', 'failed', 'not_found'], ['thing:delete', 'ok', null]],
            array_map(static fn (array $s) => [$s['definition']->name, $s['result']->status->value, $s['result']->error['kind'] ?? null], $this->seen),
        );
        foreach ($this->seen as $s) {
            $this->assertSame(['op-1', Channel::Http], [$s['principal']?->id, $s['channel']]);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $s['result']->requestId);
            $this->assertGreaterThanOrEqual(0.0, $s['result']->durationMs);
        }
        $this->assertSame(['id' => 'x'], $this->seen[4]['result']->input, 'The confirmation is not part of the audited input');
        $this->assertSame(1, $this->calls->count, 'Only the confirmed delete ran');
    }

    public function test_dado_un_campo_sensible_mal_escrito_cuando_falla_la_validacion_entonces_el_error_no_lo_repite(): void
    {
        // Dado
        $useCases = $this->useCases([SignIn::class]);

        // Cuando
        $response = $this->http($useCases, 'account:sign-in', ['name' => 'ada', 'email' => 600111222]);

        // Entonces
        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringNotContainsString('600111222', (string) $response->getBody());
        $this->assertStringNotContainsString('(got', (string) $response->getBody(), 'Like a #[Secret]: not even its type');
        $this->assertStringNotContainsString('600111222', json_encode($this->seen[0]['result']->error, JSON_THROW_ON_ERROR));
    }

    public function test_dado_un_mcp_sin_el_rol_cuando_llama_entonces_el_gancho_lo_ve_rechazado_y_la_herramienta_no_existe(): void
    {
        // Dado
        $useCases = $this->useCases([OpsReport::class]);
        $mcp = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(), new Principal('op-2', 'Grace'))->dispatcher;

        // Cuando
        try {
            $mcp->handleToolCall(new CallToolRequest(1, 'ops_report', []));
            $this->fail('The tool must not exist for this principal');
        } catch (McpServerException $e) {
            $message = $e->getMessage();
        }

        // Entonces
        $this->assertSame("Unknown tool 'ops_report'", $message);
        $this->assertSame([['ops:report', 'rejected', 'op-2', Channel::Mcp]], array_map(static fn (array $s) => [$s['definition']->name, $s['result']->status->value, $s['principal']?->id, $s['channel']], $this->seen));
        $this->assertSame(0, $this->calls->count);
    }

    public function test_dado_un_stream_cancelado_cuando_termina_entonces_el_gancho_lo_ve_cancelado(): void
    {
        // Dado
        $useCases = $this->useCases([Ticker::class]);
        $execution = $useCases->runner()->start($useCases->catalog()->get('stream:ticker'), ['max' => 1000]);

        // Cuando
        Loop::addTimer(0.03, static fn () => $execution->cancel());
        try {
            await($execution->outcome);
        } catch (\Throwable) {
        }

        // Entonces
        $this->assertSame([['stream:ticker', 'cancelled', Channel::Console, null]], array_map(static fn (array $s) => [$s['definition']->name, $s['result']->status->value, $s['channel'], $s['principal']], $this->seen));
    }

    public function test_dado_un_gancho_que_falla_cuando_se_invoca_entonces_la_llamada_sigue_y_se_registra(): void
    {
        // Dado
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = "$level $message";
            }
        };
        $broken = new class () implements OnInvoke {
            public function __invoke(Definition $definition, ?Principal $principal, Channel $channel, InvocationResult $result): void
            {
                throw new \RuntimeException('audit store down');
            }
        };
        $useCases = $this->useCases([SignIn::class], $broken, $logger);

        // Cuando
        $response = $this->http($useCases, 'account:sign-in', ['name' => 'ada', 'email' => self::EMAIL]);

        // Entonces
        $this->assertSame(200, $response->getStatusCode());
        $this->assertContains('error The OnInvoke hook failed: audit store down', $logger->lines);
    }

    public function test_the_hook_never_receives_the_result(): void
    {
        // Dado
        $useCases = $this->useCases([IssueLink::class]);
        $mcp = McpServerFactory::create($useCases->catalog(), $useCases->runner(), new ArrayContainer(), new NullLogger(), new McpOptions(), new Principal('op-1', 'Ada'))->dispatcher;

        // Cuando
        $http = $this->http($useCases, 'link:issue', ['id' => 'a1']);
        $mcp->handleToolCall(new CallToolRequest(1, 'link_issue', ['id' => 'a1']));
        $this->console($useCases, ['link:issue', '--id', 'a1']);

        // Entonces
        $this->assertStringContainsString(OneTimeLink::MARKER, (string) $http->getBody(), 'The caller gets it');
        $this->assertSame(['ok', 'ok', 'ok'], array_map(static fn (array $s) => $s['result']->status->value, $this->seen));
        foreach ($this->seen as $s) {
            $everything = serialize([$s['definition'], $s['principal'], $s['channel'], $s['result']]) . json_encode($s['result'], JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString(OneTimeLink::MARKER, $everything);
            $this->assertSame(['id' => 'a1'], $s['result']->input);
        }
    }
}
