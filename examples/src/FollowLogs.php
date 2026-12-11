<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\Mcp\Attribute\UseCase;
use Rx\Observable;

/**
 * A feed that never ends by itself: a line every 50 ms. When the client cancels (Ctrl-C, closed connection,
 * `notifications/cancelled`) the library unsubscribes and `interval` stops its timer: nobody keeps working.
 */
#[UseCase(name: 'logs:follow', description: 'Follows a live log, one line every 50 ms, until cancelled', readOnly: true, group: 'Operations', mcp: true, http: true)]
final class FollowLogs
{
    public function __construct(private readonly TickLog $ticks)
    {
    }

    /** @return Observable<array<string, mixed>> */
    public function __invoke(FollowLogsInput $in): Observable
    {
        return Observable::interval(50)
            ->take($in->max)
            ->doOnNext(fn (int $n) => $this->ticks->tick($n))
            ->map(static fn (int $n): array => ['line' => $n + 1, 'text' => 'log line ' . ($n + 1)]);
    }
}
