<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use Rx\Observable;

/**
 * A STREAMING use case: it returns an Observable instead of a promise. Every progress value reaches the client as
 * it is emitted (console line, MCP progress notification, SSE/NDJSON event); the LAST value is the result.
 */
#[UseCase(name: 'bar:import', description: 'Imports bars one by one, reporting progress; the last value is the summary', group: 'Bars', mcp: true, http: true)]
final class ImportBars
{
    /** @return Observable<array<string, mixed>> */
    public function __invoke(ImportBarsInput $in): Observable
    {
        return Observable::interval(20)                       // one item every 20 ms (stands in for real work)
            ->take($in->items)
            ->map(static fn (int $i): array => $in->failAt === $i + 1
                ? throw new BarAlreadyExists('import-' . ($i + 1))
                : ['progress' => $i + 1, 'total' => $in->items, 'message' => 'Imported bar ' . ($i + 1)])
            ->concat(Observable::of(['imported' => $in->items]));
    }
}
