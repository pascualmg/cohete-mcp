<?php

declare(strict_types=1);

namespace Cohete\Mcp\Console;

use Cohete\Mcp\Definition;
use Cohete\Mcp\Error\ValidationFailed;
use Cohete\Mcp\Schema\FieldSpec;

/**
 * Console options -> raw input array typed according to the DTO. Pure: no I/O except reading the
 * `--<secret>-file` files. Anything that cannot be coerced is left as given so that the validator reports
 * it, with its field, like any other type error.
 *
 * Accepts `--name value`, `--name=value`, a lone `--flag` (true), `--no-flag` (false), repeated
 * `--tag a --tag b` and `--tag a,b` for lists, and JSON for objects and lists (`--address '{"city":"X"}'`).
 */
final class ArgumentParser
{
    /** `--confirm` is reserved too, for destructive use cases only (their input cannot have a `confirm` field). */
    public const RESERVED = ['json', 'help', 'secrets-file'];

    /**
     * @param list<string> $args the arguments after the command name
     * @return array{input: array<string, mixed>, json: bool, help: bool, secretsFile: ?string}
     * @throws ValidationFailed
     */
    public function parse(Definition $definition, array $args): array
    {
        $byOption = [];
        foreach ($definition->input->fields as $f) {
            $byOption[$f->optionName()] = $f;
        }

        $raw = [];
        $errors = [];
        $json = $help = false;
        $secretsFile = null;

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            if ($arg === '-h') {
                $help = true;
                continue;
            }
            if (!str_starts_with($arg, '--')) {
                $errors[$arg] = 'Unexpected argument (options look like --name value)';
                continue;
            }
            $body = substr($arg, 2);
            $inline = null;
            if (str_contains($body, '=')) {
                [$body, $inline] = explode('=', $body, 2);
            }
            if ($body === 'json') {
                $json = true;
                continue;
            }
            if ($body === 'help') {
                $help = true;
                continue;
            }

            $negated = false;
            $fileOf = null;
            $spec = $byOption[$body] ?? null;
            if ($body === Definition::CONFIRM && $definition->destructive) {
                // Kept as typed (a string): the runner compares it with the confirmed field.
                $value = $inline ?? ($args[++$i] ?? null);
                if ($value === null) {
                    $errors['--confirm'] = 'Needs a value';
                } else {
                    $raw[Definition::CONFIRM] = $value;
                }
                continue;
            }
            if ($body === 'secrets-file') {
                $value = $inline ?? ($args[++$i] ?? null);
                if ($value === null) {
                    $errors['--secrets-file'] = 'Needs a value';
                } else {
                    $secretsFile = $value;
                }
                continue;
            }
            if ($spec === null && str_starts_with($body, 'no-') && ($byOption[substr($body, 3)] ?? null)?->type === 'boolean') {
                $spec = $byOption[substr($body, 3)];
                $negated = true;
            }
            if ($spec === null && str_ends_with($body, '-file') && ($byOption[substr($body, 0, -5)] ?? null)?->secret === true) {
                $spec = $byOption[substr($body, 0, -5)];
                $fileOf = $spec;
            }
            if ($spec === null) {
                $errors["--$body"] = 'Unknown option';
                $i += $this->skipValue($args, $i, $inline);
                continue;
            }
            if ($spec->secret && $fileOf === null) {
                // The value is skipped, never echoed: it would end up in the error message.
                $errors["--$body"] = "A secret is not accepted on the command line (it would end up in ps and in the shell history): use --$body-file FILE";
                $i += $this->skipValue($args, $i, $inline);
                continue;
            }

            if ($spec->type === 'boolean' && !$fileOf) {
                $value = $negated ? 'false' : ($inline ?? 'true');
            } else {
                $value = $inline ?? ($args[++$i] ?? null);
                if ($value === null) {
                    $errors["--$body"] = 'Needs a value';
                    continue;
                }
            }

            if ($fileOf !== null) {
                $content = is_file($value) && is_readable($value) ? @file_get_contents($value) : false;
                if ($content === false) {
                    $errors["--$body"] = "Cannot read the file $value";
                    continue;
                }
                $value = rtrim($content, "\r\n");
                if ($value === '' || str_contains($value, "\n")) {
                    $errors["--$body"] = 'The file must contain a single non-empty line';
                    continue;
                }
                $raw[$spec->name] = $value;
                continue;
            }

            if ($spec->type === 'array') {
                $raw[$spec->name] = [...($raw[$spec->name] ?? []), ...$this->splitList($spec, $value)];
            } else {
                $raw[$spec->name] = $this->coerce($spec, $value);
            }
        }

        if ($errors !== [] && !$help) {
            throw new ValidationFailed('Invalid command line', $errors);
        }

        return ['input' => $raw, 'json' => $json, 'help' => $help, 'secretsFile' => $secretsFile];
    }

    /** 1 if the token after `--option` is its value (so it must not be read as an option or reported), else 0. */
    /** @param list<string> $args */
    private function skipValue(array $args, int $i, ?string $inline): int
    {
        return $inline === null && isset($args[$i + 1]) && !str_starts_with($args[$i + 1], '--') ? 1 : 0;
    }

    private function coerce(FieldSpec $f, string $value): mixed
    {
        return match ($f->type) {
            'integer' => preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $value,
            'number' => is_numeric($value) ? (float) $value : $value,
            'boolean' => match (strtolower($value)) {
                'true', '1', 'yes', 'y', 'on' => true,
                'false', '0', 'no', 'n', 'off' => false,
                default => $value,
            },
            'object' => $this->json($value),
            default => $value,
        };
    }

    /** @return list<mixed> */
    private function splitList(FieldSpec $f, string $value): array
    {
        $trim = ltrim($value);
        if (str_starts_with($trim, '[')) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? array_values($decoded) : [$value];
        }
        $items = $f->itemsType === 'object' ? [$this->json($value)] : explode(',', $value);

        return array_map(fn ($item) => is_string($item) ? $this->coerce(new FieldSpec('item', $f->itemsType ?? 'string', false, true, false, null, '', false), $item) : $item, $items);
    }

    private function json(string $value): mixed
    {
        $trim = ltrim($value);
        if (str_starts_with($trim, '{')) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : $value;
        }

        return $value;
    }
}
