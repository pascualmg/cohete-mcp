<?php

declare(strict_types=1);

namespace Cohete\UseCase\Tests\Unit;

use Cohete\UseCase\Mcp\MinLevelLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class MinLevelLoggerTest extends TestCase
{
    public function test_dado_un_logger_en_debug_cuando_se_envuelve_con_minimo_info_entonces_el_debug_con_los_argumentos_no_llega(): void
    {
        // Dado
        $seen = [];
        $inner = new class ($seen) extends AbstractLogger {
            public function __construct(public array &$seen)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->seen[] = [$level, $message];
            }
        };
        $logger = new MinLevelLogger($inner);

        // Cuando
        $logger->debug('Message received', ['arguments' => ['passphrase' => 'hunter2']]);
        $logger->info('Client connected');
        $logger->error('Boom');

        // Entonces
        $this->assertSame([['info', 'Client connected'], ['error', 'Boom']], $seen);
    }
}
