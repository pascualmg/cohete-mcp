<?php

declare(strict_types=1);

namespace Cohete\Mcp\Transport;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Drops the messages below a level. php-mcp logs every JSON-RPC message, with its arguments and its
 * result, at DEBUG: with the usual debug-level logger the inputs of every tool call would land in the
 * log, secrets included. The factory wraps the logger with `info` as the minimum.
 */
final class MinLevelLogger extends AbstractLogger
{
    private const ORDER = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    public function __construct(private readonly LoggerInterface $inner, private readonly string $minimum = LogLevel::INFO)
    {
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ((self::ORDER[(string) $level] ?? 7) >= (self::ORDER[$this->minimum] ?? 1)) {
            $this->inner->log($level, $message, $context);
        }
    }
}
