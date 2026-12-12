<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;

use function React\Async\await;

/**
 * The dashboard side, end to end against the REAL example server: `GET /commands` and `POST /commands/{name}` with a
 * Bearer or with the operator's session cookie (looked up asynchronously), roles, and the audit hook writing its file.
 */
final class CommandsEndToEndTest extends TestCase
{
    use StartsExampleServer;

    private const READER = 'reader-token-0123456789abcdef';
    private const SESSION = 'example-session-0123456789';
    private const CSRF = 'example-csrf-0123456789';
    private const ORIGIN = 'https://panel.example';

    private string $audit;

    /** @return array<string, string> */
    private function env(): array
    {
        $this->audit = $this->secretsDir . '-audit.ndjson';

        return [
            'EXAMPLE_MCP_TOKEN' => self::TOKEN,
            'EXAMPLE_READER_TOKEN' => self::READER,
            'EXAMPLE_OPERATOR_SESSION' => self::SESSION . ':' . self::CSRF,
            'EXAMPLE_PANEL_ORIGIN' => self::ORIGIN,
            'EXAMPLE_AUDIT_FILE' => $this->audit,
        ];
    }

    /** @param array<string, string> $headers */
    private function get(string $url, array $headers): ResponseInterface
    {
        return await((new Browser())->withRejectErrorResponse(false)->get($url, $headers));
    }

    /** @param array<string, string> $headers */
    private function post(string $url, array $headers, string $body): ResponseInterface
    {
        return await((new Browser())->withRejectErrorResponse(false)->post($url, ['Content-Type' => 'application/json', ...$headers], $body));
    }

    /** @return list<string> */
    private static function names(ResponseInterface $r): array
    {
        return array_column(json_decode((string) $r->getBody(), true)['commands'] ?? [], 'name');
    }

    public function test_dado_el_servidor_de_ejemplo_cuando_el_dashboard_lista_y_ejecuta_con_bearer_o_cookie_entonces_ve_y_corre_solo_lo_suyo_y_queda_auditado(): void
    {
        // Dado
        $base = $this->startServer($this->env());
        $cookie = ['Cookie' => 'op_session=' . self::SESSION];

        // Cuando
        $byOperator = $this->get("$base/commands", ['Authorization' => 'Bearer ' . self::TOKEN]);
        $byReader = $this->get("$base/commands", ['Authorization' => 'Bearer ' . self::READER]);
        $byCookie = $this->get("$base/commands", $cookie);
        $anonymous = $this->get("$base/commands", []);
        $found = $this->post("$base/commands/bar:find", [...$cookie, 'Origin' => self::ORIGIN, 'X-CSRF-Token' => self::CSRF], '{"slug":"demo"}');
        $withoutCsrf = $this->post("$base/commands/bar:find", [...$cookie, 'Origin' => self::ORIGIN], '{"slug":"demo"}');
        $readerUnpublish = $this->post("$base/commands/bar:unpublish", ['Authorization' => 'Bearer ' . self::READER], '{"slug":"demo","confirm":"demo"}');
        $unknown = $this->post("$base/commands/bar:nope", ['Authorization' => 'Bearer ' . self::READER], '{}');
        $mcpOnly = $this->post("$base/commands/bar:register", ['Authorization' => 'Bearer ' . self::TOKEN], '{"slug":"abc","name":"X"}');

        // Entonces
        $this->assertSame(['bar:find', 'bar:import', 'bar:unpublish', 'logs:follow', 'menu:price'], self::names($byOperator), 'bar:register is MCP only: not in the catalog');
        $this->assertSame(['bar:find', 'bar:import', 'logs:follow', 'menu:price'], self::names($byReader), 'bar:unpublish needs the role platform');
        $this->assertSame(['bar:find', 'bar:import', 'bar:unpublish', 'logs:follow', 'menu:price'], self::names($byCookie));
        $this->assertSame(401, $anonymous->getStatusCode());
        $this->assertSame(200, $found->getStatusCode(), (string) $found->getBody());
        $this->assertSame('Demo Bar', json_decode((string) $found->getBody(), true)['name']);
        $this->assertSame(401, $withoutCsrf->getStatusCode());
        $this->assertSame(404, $readerUnpublish->getStatusCode());
        $this->assertSame(str_replace('bar:nope', 'X', (string) $unknown->getBody()), str_replace('bar:unpublish', 'X', (string) $readerUnpublish->getBody()));
        $this->assertSame(404, $mcpOnly->getStatusCode());
        $lines = array_map(static fn (string $l): array => json_decode($l, true), file($this->audit, FILE_IGNORE_NEW_LINES) ?: []);
        $this->assertSame(
            [['bar:find', 'example-operator', 'http', 'ok'], ['bar:unpublish', 'example-reader', 'http', 'rejected']],
            array_map(static fn (array $l): array => [$l['use_case'], $l['principal'], $l['channel'], $l['status']], $lines),
        );
        $this->assertSame(['slug' => 'demo'], $lines[1]['input'], 'Sanitized: no confirm');
        @unlink($this->audit);
    }
}
