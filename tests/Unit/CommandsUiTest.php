<?php

declare(strict_types=1);

namespace Cohete\Mcp\Tests\Unit;

use Cohete\Mcp\Http\CommandsUi;
use PHPUnit\Framework\TestCase;

/** The web component ships inside the package, and the app finds it without copying it by hand. */
final class CommandsUiTest extends TestCase
{
    public function test_the_asset_path_exists_and_is_a_module(): void
    {
        // Cuando
        $path = CommandsUi::path();

        // Entonces
        $this->assertFileExists($path);
        $this->assertSame('cohete-commands.js', basename($path));
        $this->assertSame($path, realpath($path), 'An absolute, canonical path');
        $source = (string) file_get_contents($path);
        $this->assertMatchesRegularExpression('/^export async function runCommand\(/m', $source, 'An ES module that exports runCommand');
        $this->assertStringContainsString("customElements.define('cohete-commands'", $source);
        $this->assertStringNotContainsString('innerHTML', $source, 'Nothing from the server is written as HTML');
        $this->assertStringNotContainsString('window.open', $source, 'Links, never popups');
    }
}
