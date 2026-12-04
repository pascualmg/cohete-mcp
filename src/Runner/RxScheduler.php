<?php

declare(strict_types=1);

namespace Cohete\Mcp\Runner;

use React\EventLoop\Loop;
use Rx\Scheduler;
use Rx\Scheduler\EventLoopScheduler;

/** Makes RxPHP's time operators (`interval`, `timer`, `throttle`...) run on ReactPHP's loop, unless the app already chose a scheduler. */
final class RxScheduler
{
    private static bool $done = false;

    public static function ensureDefault(): void
    {
        if (self::$done) {
            return;
        }
        self::$done = true;
        try {
            Scheduler::getDefault();
        } catch (\Throwable) {
            Scheduler::setDefaultFactory(static fn () => new EventLoopScheduler(Loop::get()));
        }
    }
}
