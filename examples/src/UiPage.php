<?php

declare(strict_types=1);

namespace Cohete\Mcp\Examples;

use Cohete\HttpServer\HttpRequestHandler;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

/**
 * EXAMPLE, not part of the library: `GET /ui`, a dashboard page with `<cohete-commands>`. The page knows the CSRF
 * token of the session (an app's own template would put it there) and gives the component a `fetcher` that adds it:
 * the component itself knows nothing about cookies or CSRF. `?lang=es` for the Spanish texts.
 */
final class UiPage implements HttpRequestHandler
{
    /** @param \Closure(string): PromiseInterface<array{principal: \Cohete\Mcp\Principal, csrf: string}|null> $sessions */
    public function __construct(private readonly \Closure $sessions, private readonly string $cookieName = 'op_session')
    {
    }

    public function __invoke(ServerRequestInterface $request, ?array $routeParams): ResponseInterface|PromiseInterface
    {
        $lang = ($request->getQueryParams()['lang'] ?? 'en') === 'es' ? 'es' : 'en';
        $sessionId = $request->getCookieParams()[$this->cookieName] ?? '';

        return ($this->sessions)(is_string($sessionId) ? $sessionId : '')->then(
            static fn (?array $session): ResponseInterface => new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self'; frame-ancestors 'none'; base-uri 'none'",
            ], self::html($lang, $session['csrf'] ?? '')),
        );
    }

    private static function html(string $lang, string $csrf): string
    {
        $csrf = htmlspecialchars($csrf, ENT_QUOTES);

        return <<<HTML
            <!doctype html>
            <html lang="$lang">
            <head>
              <meta charset="utf-8">
              <meta name="viewport" content="width=device-width, initial-scale=1">
              <meta name="csrf-token" content="$csrf">
              <title>cohete-mcp dashboard</title>
              <style>body{font-family:system-ui,sans-serif;margin:0;padding:1rem}</style>
            </head>
            <body>
              <h1>Dashboard</h1>
              <p id="login" hidden><a href="/ui/login">Log in (example operator)</a></p>
              <cohete-commands catalog="/commands" run="/commands"></cohete-commands>
              <script type="module">
                const csrf = document.querySelector('meta[name="csrf-token"]').content;
                const panel = document.querySelector('cohete-commands');
                // Set before the module defines the element: the catalog is already asked through it.
                panel.fetcher = (url, init = {}) => {
                  const headers = new Headers(init.headers);
                  headers.set('X-CSRF-Token', csrf);
                  return fetch(url, { ...init, headers });
                };
                panel.addEventListener('cohete-commands:unauthorized', () => { document.getElementById('login').hidden = false; });
                await import('/ui/cohete-commands.js');
              </script>
            </body>
            </html>
            HTML;
    }
}
