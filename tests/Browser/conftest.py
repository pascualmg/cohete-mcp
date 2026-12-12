"""Fixtures of the browser tests: the REAL example server (examples/serve.php on a free port, with an operator session)
and a Chromium from Playwright. `make ui-test` inside `nix develop`."""
from __future__ import annotations

import os
import shutil
import socket
import subprocess
import tempfile
import time
from pathlib import Path

import pytest
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
TOKEN = "browser-test-token-0123456789abcdef"
SESSION = "browser-session-0123456789"
CSRF = "browser-csrf-0123456789"


def _free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


@pytest.fixture(scope="session")
def base():
    port = _free_port()
    origin = f"http://127.0.0.1:{port}"
    secrets = tempfile.mkdtemp(prefix="cohete-mcp-ui-")
    env = {
        "PATH": os.environ.get("PATH", ""),
        "HOST": "127.0.0.1",
        "PORT": str(port),
        "EXAMPLE_MCP_TOKEN": TOKEN,
        "EXAMPLE_OPERATOR_SESSION": f"{SESSION}:{CSRF}",
        "EXAMPLE_PANEL_ORIGIN": origin,
        "EXAMPLE_SECRETS_DIR": secrets,
    }
    server = subprocess.Popen(["php", str(ROOT / "examples/serve.php")], cwd=ROOT, env=env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            try:
                socket.create_connection(("127.0.0.1", port), timeout=0.1).close()
                break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError("The example server did not start")
        yield origin
    finally:
        server.terminate()
        server.wait(5)
        shutil.rmtree(secrets, ignore_errors=True)


@pytest.fixture(scope="session")
def browser():
    with sync_playwright() as p:
        b = p.chromium.launch()
        yield b
        b.close()


# Records every window.open (there must be none) and every `cohete-commands:unauthorized`.
SPY = """
window.__opened = [];
const realOpen = window.open;
window.open = (...args) => { window.__opened.push(args); return null; };
window.__unauthorized = 0;
document.addEventListener('cohete-commands:unauthorized', () => { window.__unauthorized++; });
"""


def open_panel(browser, base: str, *, logged_in: bool = True, width: int = 1024, height: int = 800):
    context = browser.new_context(viewport={"width": width, "height": height}, locale="es-ES", timezone_id="Europe/Madrid")
    if logged_in:
        context.add_cookies([{"name": "op_session", "value": SESSION, "url": base}])
    context.add_init_script(SPY)
    page = context.new_page()
    page._ui_errors = []  # uncaught exceptions of the page: a test fails with any
    page.on("pageerror", lambda e: page._ui_errors.append(str(e)))
    page.goto(f"{base}/ui?lang=es")
    return page


@pytest.fixture
def panel(browser, base):
    page = open_panel(browser, base)
    page.wait_for_selector("details.cc-group")
    yield page
    errors = page._ui_errors
    page.context.close()
    assert errors == [], errors
