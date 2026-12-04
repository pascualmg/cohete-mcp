<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Stream\ReadableStreamInterface;

use function React\Async\await;

/** Reads a streaming HTTP body (SSE or NDJSON) into events, until a condition, the end of the stream, or a timeout. */
final class Streams
{
    /**
     * @param \Closure(list<array<string, mixed>>): bool $until
     * @return list<array<string, mixed>> SSE: ['event' => name, 'data' => decoded JSON]; NDJSON: the decoded line
     */
    public static function collect(ReadableStreamInterface $body, \Closure $until, bool $sse = true, float $timeout = 8.0): array
    {
        $events = [];
        $buffer = '';
        $deferred = new Deferred();
        $done = static function () use (&$events, $deferred): void {
            $deferred->resolve($events);
        };
        $body->on('data', function (string $chunk) use (&$buffer, &$events, $sse, $until, $deferred): void {
            $buffer .= str_replace("\r\n", "\n", $chunk);
            $separator = $sse ? "\n\n" : "\n";
            while (($pos = strpos($buffer, $separator)) !== false) {
                $frame = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + strlen($separator));
                if ($frame === '' || str_starts_with($frame, ':')) {
                    continue;
                }
                $events[] = $sse ? self::sse($frame) : (array) json_decode($frame, true);
            }
            if ($until($events)) {
                $deferred->resolve($events);
            }
        });
        $body->on('end', $done);
        $body->on('close', $done);
        $timer = Loop::addTimer($timeout, static fn () => $deferred->reject(new \RuntimeException('Timed out reading the stream')));
        try {
            return await($deferred->promise());
        } finally {
            Loop::cancelTimer($timer);
        }
    }

    /** @return array<string, mixed> */
    private static function sse(string $frame): array
    {
        $event = 'message';
        $data = [];
        foreach (explode("\n", $frame) as $line) {
            if (str_starts_with($line, 'event: ')) {
                $event = substr($line, 7);
            } elseif (str_starts_with($line, 'data: ')) {
                $data[] = substr($line, 6);
            }
        }

        return ['event' => $event, 'data' => json_decode(implode("\n", $data), true)];
    }

    /** Waits (the loop keeps running). */
    public static function pause(float $seconds): void
    {
        $d = new Deferred();
        Loop::addTimer($seconds, static fn () => $d->resolve(null));
        await($d->promise());
    }
}
