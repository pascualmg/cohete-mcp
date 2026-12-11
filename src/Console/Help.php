<?php

declare(strict_types=1);

namespace Cohete\Mcp\Console;

use Cohete\Mcp\Catalog;
use Cohete\Mcp\Definition;
use Cohete\Mcp\Schema\FieldSpec;

/** Help text, derived from the same schema the MCP tool publishes. */
final class Help
{
    public static function listing(Catalog $catalog, string $program): string
    {
        $defs = array_values(array_filter($catalog->all(), static fn (Definition $d) => $d->console));
        $width = max([0, ...array_map(static fn (Definition $d) => strlen($d->name), $defs)]);
        $out = "Usage: $program <command> [options]\n       $program <command> --help\n\nCommands:\n";
        foreach ($defs as $d) {
            $out .= '  ' . str_pad($d->name, $width) . '  ' . $d->description . "\n";
        }

        return $out . "\nCommon options: --json (machine-readable output), --help.\n"
            . "Exit codes: 0 ok, 1 unexpected error, 2 invalid input, 3 not found, 4 conflict, 5 business rule.\n";
    }

    public static function command(Definition $d, string $program): string
    {
        $out = "{$d->name}  {$d->description}\n\nUsage: $program {$d->name} [options]\n";
        $rows = [];
        foreach ($d->input->fields as $f) {
            $label = '--' . $f->optionName() . ($f->type === 'boolean' && !$f->secret ? '' : ($f->secret ? '-file FILE' : ' <' . self::typeLabel($f) . '>'));
            $rows[] = [$label, self::describe($f)];
        }
        if ($d->destructive) {
            $what = $d->confirm !== null && ($f = $d->input->field($d->confirm)) !== null ? 'the value of --' . $f->optionName() : "`{$d->name}`";
            $rows[] = ['--confirm <string>', "(required) Destructive: type $what again to confirm"];
        }
        $rows[] = ['--json', 'Print the result as JSON (errors too, on stderr)'];
        $rows[] = ['--help', 'This help'];
        if ($d->resultClass !== null && \Cohete\Mcp\Runner\ResultNormalizer::declaresSecrets($d->resultClass)) {
            $rows[] = ['--secrets-file FILE', 'Where the secrets of the result go (0600, must not exist). They are never printed'];
        }
        $width = max(array_map(static fn (array $r) => strlen($r[0]), $rows));
        $out .= "\nOptions:\n";
        foreach ($rows as [$label, $text]) {
            $out .= '  ' . str_pad($label, $width) . '  ' . $text . "\n";
        }

        return $out;
    }

    private static function typeLabel(FieldSpec $f): string
    {
        if ($f->enumValues !== null) {
            return implode('|', array_map('strval', $f->enumValues));
        }

        return match ($f->type) {
            'integer' => 'int', 'number' => 'number', 'boolean' => 'bool',
            'array' => 'list', 'object' => 'json', default => 'string',
        };
    }

    private static function describe(FieldSpec $f): string
    {
        $parts = [$f->required ? '(required)' : '(optional)'];
        if ($f->description !== '') {
            $parts[] = $f->description;
        }
        if ($f->secret) {
            $parts[] = 'Read from a file, never inline.';
        }
        $c = [];
        foreach (['minLength' => 'min length', 'maxLength' => 'max length', 'minimum' => 'min', 'maximum' => 'max'] as $k => $label) {
            if ($f->$k !== null) {
                $c[] = "$label {$f->$k}";
            }
        }
        if ($f->hasDefault && (is_scalar($f->default) || $f->default instanceof \BackedEnum)) {
            $d = $f->default instanceof \BackedEnum ? $f->default->value : $f->default;
            $c[] = 'default ' . (is_bool($d) ? ($d ? 'true' : 'false') : (string) $d);
        }
        if ($f->type === 'array') {
            $c[] = 'repeatable or comma-separated';
        }
        if ($c !== []) {
            $parts[] = '[' . implode(', ', $c) . ']';
        }

        return implode(' ', $parts);
    }
}
