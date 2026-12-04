<?php

declare(strict_types=1);

// EXAMPLE_MCP_TOKEN=$(openssl rand -hex 32) PORT=8080 php examples/serve.php
// Without EXAMPLE_MCP_TOKEN it refuses to start: the MCP is never open.

use Cohete\HttpServer\Kernel;
use Cohete\HttpServer\ReactHttpServer;
use Cohete\Mcp\Transport\StreamableHttpTransport;
use React\EventLoop\Loop;

$token = getenv('EXAMPLE_MCP_TOKEN');
if (!is_string($token) || $token === '') {
    fwrite(STDERR, "Set EXAMPLE_MCP_TOKEN (at least 16 characters): the MCP server does not start without a token.\n");
    exit(1);
}

$container = (require __DIR__ . '/bootstrap.php')($token);
$container->get(StreamableHttpTransport::class); // fail early on a wrong configuration

ReactHttpServer::init(
    host: getenv('HOST') ?: '127.0.0.1',
    port: getenv('PORT') ?: '8080',
    kernel: new Kernel($container, __DIR__ . '/routes.json'),
);

Loop::get()->run();
