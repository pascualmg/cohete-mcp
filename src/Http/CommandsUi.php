<?php

declare(strict_types=1);

namespace Cohete\Mcp\Http;

/**
 * The `<cohete-commands>` web component (an ES module, no build, no dependencies) that ships with the library: it
 * builds a dashboard from `GET /commands` and runs them with `POST /commands/{name}`. The library does not serve it:
 * the app serves the file at `path()` wherever and however it wants (its own route, its own cache headers, its CSP).
 *
 *     import { runCommand } from '/your/path/cohete-commands.js';
 *     <cohete-commands catalog="/commands" run="/commands"></cohete-commands>
 */
final class CommandsUi
{
    private function __construct()
    {
    }

    /** Absolute path of `assets/cohete-commands.js` inside the installed package. */
    public static function path(): string
    {
        return dirname(__DIR__, 2) . '/assets/cohete-commands.js';
    }
}
