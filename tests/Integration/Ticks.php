<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Integration;

use PHPUnit\Framework\Attributes\After;

/** Observes the producer of `logs:follow` through the file where the example notes each tick it emits. */
trait Ticks
{
    private string $ticksFile;

    private function newTicksFile(): string
    {
        return $this->ticksFile = sys_get_temp_dir() . '/cohete-mcp-ticks-' . bin2hex(random_bytes(4));
    }

    private function ticks(): int
    {
        return is_file($this->ticksFile) ? count(file($this->ticksFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    }

    /** After the cancellation the producer must stop: the count does not move while it would have emitted ~8 more ticks. */
    private function assertProducerStopped(string $reason): void
    {
        usleep(150_000); // what was already in flight
        $before = $this->ticks();
        $this->assertGreaterThan(0, $before, 'The producer had been emitting');
        usleep(400_000);
        $this->assertSame($before, $this->ticks(), "Producer still emitting after: $reason");
    }

    #[After]
    protected function cleanTicks(): void
    {
        if (isset($this->ticksFile) && is_file($this->ticksFile)) {
            unlink($this->ticksFile);
        }
    }
}
