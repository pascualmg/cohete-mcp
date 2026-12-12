<?php

declare(strict_types=1);

// Child process of McpStreamableHttpEndToEndTest: the example app's container, an MCP session open, then the handler
// closed (`twice` as the first argument: closed two times) and the loop run. It must end by itself.

use Cohete\Mcp\Http\McpStreamableHttpHandler;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use React\EventLoop\Loop;

$container = (require dirname(__DIR__, 3) . '/examples/bootstrap.php')('close-test-token-0123456789abcdef');
$handler = $container->get(McpStreamableHttpHandler::class);
$container->get(StreamableHttpTransport::class)->openSession();

$handler->close();
if (($argv[1] ?? '') === 'twice') {
    $handler->close();
}
Loop::run();
echo "loop ended\n";
