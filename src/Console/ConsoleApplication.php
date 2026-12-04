<?php

declare(strict_types=1);

namespace Cohete\UseCase\Console;

use Cohete\UseCase\Catalog;
use Cohete\UseCase\Error\UseCaseError;
use Cohete\UseCase\Error\ValidationFailed;
use Cohete\UseCase\Runner\Outcome;
use Cohete\UseCase\Runner\UseCaseRunner;
use React\EventLoop\Loop;

/**
 * `bin/console <name> --option value [--json] [--help]`: the console adapter.
 *
 * stdout carries only the result; errors go to stderr (text, or JSON with --json). Exit code: 0 ok,
 * 1 unexpected, 2 invalid input (also unknown command), 3 not found, 4 conflict, 5 business rule.
 *
 *     exit((new ConsoleApplication($catalog, $runner))->run($argv));
 */
final class ConsoleApplication
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @param resource $stdout
     * @param resource $stderr
     * @param (\Closure(): void)|null $onFinish runs when the use case settles, before returning: close pools and connections here
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly UseCaseRunner $runner,
        private readonly string $program = 'bin/console',
        private $stdout = STDOUT,
        private $stderr = STDERR,
        private readonly ?\Closure $onFinish = null,
    ) {
    }

    /** @param list<string> $argv as in `$argv` (the script name first) */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? null;
        if ($command === null || in_array($command, ['list', 'help', '-h', '--help'], true)) {
            fwrite($this->stdout, Help::listing($this->catalog, $this->program));

            return 0;
        }

        $definition = $this->catalog->get($command);
        if ($definition === null || !$definition->console) {
            fwrite($this->stderr, "Unknown command '$command'.\n\n" . Help::listing($this->catalog, $this->program));

            return 2;
        }

        $json = in_array('--json', $argv, true);
        try {
            $parsed = (new ArgumentParser())->parse($definition, array_slice($argv, 2));
        } catch (ValidationFailed $e) {
            return $this->fail($e, $json, $definition->input->fields);
        }
        if ($parsed['help']) {
            fwrite($this->stdout, Help::command($definition, $this->program));

            return 0;
        }

        $exit = null;
        $this->runner->run($definition, $parsed['input'], $parsed['secretsFile'])->then(
            function (Outcome $outcome) use (&$exit, $parsed): void {
                fwrite($this->stdout, $parsed['json'] ? $this->json($outcome) : $this->text($outcome));
                $exit = 0;
            },
            function (\Throwable $e) use (&$exit, $parsed, $definition): void {
                $exit = $this->fail($e instanceof UseCaseError ? $e : $this->runner->toError($e), $parsed['json'], $definition->input->fields);
            },
        )->then(function (): void {
            if ($this->onFinish !== null) {
                ($this->onFinish)();
            }
            Loop::stop();
        });
        // Already settled: nothing to wait for (the loop would only wait on connections the app left open).
        if ($exit === null) {
            Loop::run();
        }

        return $exit ?? 1;
    }

    /** @param list<\Cohete\UseCase\Schema\FieldSpec> $fields */
    private function fail(UseCaseError $e, bool $json, array $fields): int
    {
        if ($json) {
            fwrite($this->stderr, json_encode(['error' => $e->toArray()], self::JSON) . "\n");

            return $e->kind()->exitCode();
        }
        $options = [];
        foreach ($fields as $f) {
            $options[$f->name] = '--' . $f->optionName();
        }
        $out = "Error ({$e->kind()->value}): {$e->getMessage()}\n";
        foreach ($e->fields as $field => $message) {
            $field = (string) $field;
            $top = explode('.', $field, 2);
            if (isset($options[$top[0]])) {
                $label = $options[$top[0]] . (isset($top[1]) ? ".{$top[1]}" : '');
            } else {
                $label = preg_match('/^[a-z][a-z_]*$/', $field) === 1 ? '--' . str_replace('_', '-', $field) : $field;
            }
            $out .= "  $label: $message\n";
        }
        fwrite($this->stderr, $out);

        return $e->kind()->exitCode();
    }

    private function json(Outcome $o): string
    {
        $payload = $o->toPayload();

        return json_encode($payload === null || $payload === [] ? new \stdClass() : $payload, self::JSON) . "\n";
    }

    private function scalar(mixed $v): string
    {
        return match (true) {
            $v === null => 'null',
            is_bool($v) => $v ? 'true' : 'false',
            is_scalar($v) => (string) $v,
            default => json_encode($v, self::JSON),
        };
    }

    private function text(Outcome $o): string
    {
        $d = $o->data;
        if ($d === null || $d === []) {
            $out = "OK\n";
        } elseif (is_array($d) && !array_is_list($d)) {
            $out = '';
            foreach ($d as $k => $v) {
                $out .= "$k: " . $this->scalar($v) . "\n";
            }
        } else {
            $out = (is_scalar($d) ? (string) $d : json_encode($d, self::JSON)) . "\n";
        }
        if ($o->secretsFile !== null) {
            $out .= "The secrets are in {$o->secretsFile} (0600). Hand them over through a safe channel and delete the file.\n";
        }

        return $out;
    }
}
