<?php

declare(strict_types=1);

namespace Cohete\Mcp\Console;

use Cohete\Mcp\Catalog;
use Cohete\Mcp\Channel;
use Cohete\Mcp\Error\Cancelled;
use Cohete\Mcp\Error\UseCaseError;
use Cohete\Mcp\Error\ValidationFailed;
use Cohete\Mcp\Invocation;
use Cohete\Mcp\Principal;
use Cohete\Mcp\Runner\Outcome;
use Cohete\Mcp\Runner\UseCaseRunner;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

use function React\Async\async;
use function React\Promise\resolve;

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
     * @param Principal|(\Closure(): (Principal|PromiseInterface<?Principal>|null))|null $principal who runs it, as the APP
     *        resolves it (its own global option, the system user...). null = nobody identified. The use case gets it in
     *        its Invocation, channel `console`. When finding out takes I/O (an operator looked up in the database), give
     *        a Closure: it is called only when a command really runs, INSIDE the library's `Loop::run()` and in a fiber
     *        (it may `await`), and may return the Principal or a promise of it. Do not `await` it yourself before
     *        `run()`: running the loop twice (once to await, once here) breaks connection pools such as react/mysql's.
     *        If it throws or rejects, nothing runs: a UseCaseError keeps its kind (exit 2..5), anything else is exit 1.
     */
    public function __construct(
        private readonly Catalog $catalog,
        private readonly UseCaseRunner $runner,
        private readonly string $program = 'bin/console',
        private $stdout = STDOUT,
        private $stderr = STDERR,
        private readonly ?\Closure $onFinish = null,
        private readonly Principal|\Closure|null $principal = null,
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
        $run = new \stdClass();
        $run->looping = false;
        $run->execution = null;
        $run->abort = null; // while the principal is being resolved, Ctrl-C ends the wait...
        $run->aborted = false; // ...and the use case does not run when it arrives
        /** @var array<int, \Closure(): void> $signals */
        $signals = [];
        // A streaming use case prints one line per emitted value (NDJSON with --json) while it runs.
        $onItem = function (mixed $data) use ($parsed): void {
            fwrite($this->stdout, ($parsed['json'] ? json_encode($data ?? new \stdClass(), self::JSON) : $this->line($data)) . "\n");
        };
        $execute = function (?Principal $principal) use ($definition, $parsed, $onItem, $run): PromiseInterface {
            if ($run->aborted) {
                return \React\Promise\reject(new Cancelled());
            }
            $run->abort = null;
            $run->execution = $this->runner->start($definition, $parsed['input'], $parsed['secretsFile'], $onItem, Invocation::of(Channel::Console, $principal));

            return $run->execution->outcome;
        };
        if ($this->principal instanceof \Closure) {
            // Resolved INSIDE the loop that this run starts below, in a fiber: never a second Loop::run() of its own.
            $resolver = $this->principal;
            $deferred = new \React\Promise\Deferred();
            $run->abort = static function () use ($deferred, $run): void {
                $run->aborted = true;
                $deferred->reject(new Cancelled());
            };
            Loop::futureTick(static function () use ($resolver, $deferred, $execute): void {
                resolve(async($resolver)())
                    ->then(static fn (?Principal $p): PromiseInterface => $execute($p)) // anything else: a TypeError, exit 1
                    ->then($deferred->resolve(...), $deferred->reject(...));
            });
            $outcome = $deferred->promise();
        } else {
            $outcome = $execute($this->principal);
        }
        $outcome->then(
            function (Outcome $outcome) use (&$exit, $parsed): void {
                fwrite($this->stdout, $outcome->streamed ? $this->streamedTail($outcome, $parsed['json']) : ($parsed['json'] ? $this->json($outcome) : $this->text($outcome)));
                $exit = 0;
            },
            function (\Throwable $e) use (&$exit, $parsed, $definition): void {
                $exit = $this->fail($e instanceof UseCaseError ? $e : $this->runner->toError($e), $parsed['json'], $definition->input->fields);
            },
        )->then(function () use (&$signals, $run): void {
            foreach ($signals as $signal => $handler) {
                Loop::removeSignal($signal, $handler);
            }
            if ($this->onFinish !== null) {
                ($this->onFinish)();
            }
            if ($run->looping) {
                Loop::stop(); // only a loop that WE started: stopping someone else's (react/async's scheduler) would break it
            }
        });
        // Already settled: nothing to wait for (the loop would only wait on connections the app left open).
        if ($exit === null) {
            // Ctrl-C (or SIGTERM) cancels: a streaming use case is unsubscribed, so the producer stops.
            foreach ([SIGINT, SIGTERM] as $signal) {
                $handler = static fn () => $run->abort !== null ? ($run->abort)() : $run->execution?->cancel();
                try {
                    Loop::addSignal($signal, $handler);
                    $signals[$signal] = $handler;
                } catch (\Throwable) {
                    // no pcntl: no signals
                }
            }
            $run->looping = true;
            Loop::run();
        }

        return $exit ?? 1;
    }

    /** @param list<\Cohete\Mcp\Schema\FieldSpec> $fields */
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

    /** The last value was already printed as the last item; only the secrets location is left to say. */
    private function streamedTail(Outcome $o, bool $json): string
    {
        if ($o->secretsFile === null) {
            return '';
        }

        return $json
            ? json_encode(['secrets_file' => $o->secretsFile], self::JSON) . "\n"
            : "The secrets are in {$o->secretsFile} (0600). Hand them over through a safe channel and delete the file.\n";
    }

    /** One line for one emitted value: a scalar as is, anything else as compact JSON. */
    private function line(mixed $data): string
    {
        return is_string($data) ? $data : $this->scalar($data);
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
