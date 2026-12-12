"""<cohete-commands> in a real Chromium against the real example server (`/ui`). The server decides; the component only
draws the forms, sends what was typed in the right types and shows the answer without ever writing it as HTML."""
from __future__ import annotations

import json

from conftest import CSRF, open_panel


def command(page, name: str):
    """Opens the command (and its group) and gives its <details>."""
    details = page.locator(f'details.cc-command[data-command="{name}"]')
    details.evaluate("d => { d.closest('details.cc-group').open = true; d.open = true; }")
    return details


def fill_price(details, *, item="Caña", price="12,50", link=None):
    details.locator('[name="slug"]').fill("demo")
    details.locator('[name="item"]').fill(item)
    details.locator('[name="size"]').select_option("small")
    details.locator('[name="price"]').fill(price)
    if link is not None:
        details.locator('[name="link"]').fill(link)


def run(page, details, name: str):
    """Clicks the button and waits for the POST answer."""
    with page.expect_response(lambda r: r.url.endswith(f"/commands/{name}") and r.request.method == "POST") as answer:
        details.locator("button.cc-button").click()
    details.locator(".cc-output > *").first.wait_for()
    return answer.value


def test_the_catalog_renders_one_form_per_command_grouped(panel):
    groups = panel.locator("details.cc-group")
    seen = groups.evaluate_all("""gs => gs.map(g => [g.dataset.group, g.open,
        [...g.querySelectorAll('details.cc-command')].map(c => [c.dataset.command, c.querySelectorAll('form').length])])""")
    assert seen == [
        ["Bars", True, [["bar:find", 1], ["bar:import", 1], ["bar:unpublish", 1]]],
        ["Operations", False, [["logs:follow", 1]]],
        ["Menu", False, [["menu:price", 1]]],
    ]
    assert panel.locator('details.cc-command[data-command="bar:find"] .cc-description').text_content() == "Finds a bar by its slug"


def test_enum_is_a_select_and_required_is_required(panel):
    details = command(panel, "menu:price")
    size = details.locator('[name="size"]')
    assert size.evaluate("e => e.tagName") == "SELECT"
    assert size.locator("option").evaluate_all("os => os.map(o => o.value)") == ["", "small", "large"]
    for name in ("slug", "item", "size", "price"):
        assert details.locator(f'[name="{name}"]').evaluate("e => e.required"), name
        assert details.locator(f'[data-field="{name}"] label .cc-required').count() == 1, name
    for name in ("from", "link"):
        assert not details.locator(f'[name="{name}"]').evaluate("e => e.required"), name
    assert details.locator('[name="from"]').get_attribute("type") == "date"
    assert details.locator('[name="link"]').get_attribute("type") == "url"
    help_id = details.locator('[name="item"]').get_attribute("aria-describedby")
    assert details.locator(f"#{help_id}").text_content() == "Name of the item, as on the menu"

    # An empty form does not even leave the browser.
    posts = []
    panel.on("request", lambda r: posts.append(r) if r.method == "POST" else None)
    details.locator("button.cc-button").click()
    panel.wait_for_timeout(300)
    assert posts == []


def test_cents_accepts_comma_and_sends_integer(panel):
    details = command(panel, "menu:price")
    fill_price(details, price="12,50")

    answer = run(panel, details, "menu:price")

    assert json.loads(answer.request.post_data)["price"] == 1250
    assert answer.status == 200
    assert details.locator('dd[data-key="price"]').text_content().replace(" ", " ") == "12,50 €"
    assert details.locator(".cc-message").text_content() == "Caña (small) now costs 12.50 in Demo Bar"


def test_destructive_needs_confirm_and_sends_it(panel):
    details = command(panel, "bar:unpublish")
    button = details.locator("button.cc-button")
    assert button.text_content() == "Ejecutar (no se deshace)"
    assert "cc-danger" in button.get_attribute("class")
    details.locator('[name="slug"]').fill("demo")
    assert button.is_disabled()
    label = details.locator(".cc-confirm label").text_content()
    assert "slug" in label and "confirmar" in label

    details.locator(".cc-confirm input").fill("demo")
    assert button.is_enabled()
    answer = run(panel, details, "bar:unpublish")

    assert json.loads(answer.request.post_data) == {"slug": "demo", "confirm": "demo"}
    assert answer.status == 200
    assert details.locator('dd[data-key="slug"]').text_content() == "demo"


def test_server_rejects_a_destructive_without_confirm_even_if_the_button_is_forced(panel):
    details = command(panel, "bar:unpublish")
    details.locator('[name="slug"]').fill("demo")
    details.locator("button.cc-button").evaluate("b => b.disabled = false")

    answer = run(panel, details, "bar:unpublish")

    assert answer.status == 400
    assert answer.json()["error"]["code"] == "confirmation_required"
    assert "confirm" not in json.loads(answer.request.post_data)
    assert details.locator('.cc-output [role="alert"]').is_visible()
    assert details.locator(".cc-confirm input").get_attribute("aria-invalid") == "true"


def test_one_submit_at_a_time(panel):
    details = command(panel, "menu:price")
    fill_price(details)
    posts = []
    panel.on("request", lambda r: posts.append(r) if r.method == "POST" else None)

    details.locator("button.cc-button").dblclick()
    details.locator(".cc-message").wait_for()
    panel.wait_for_timeout(300)

    assert len(posts) == 1
    assert details.locator("button.cc-button").text_content() == "Ejecutar"


def test_field_errors_next_to_their_field(panel):
    details = command(panel, "bar:find")
    assert details.locator("button.cc-button").text_content() == "Consultar"
    details.locator('[name="slug"]').fill("nope")

    answer = run(panel, details, "bar:find")

    assert answer.status == 404
    slug = details.locator('[data-field="slug"]')
    error = slug.locator(".cc-field-error")
    assert error.is_visible() and error.text_content() == "Not found"
    assert slug.locator("input").get_attribute("aria-invalid") == "true"
    assert error.get_attribute("id") in slug.locator("input").get_attribute("aria-describedby").split()
    assert details.locator('.cc-output [role="alert"]').text_content() == "There is no bar 'nope'"


def test_uri_result_is_a_link_not_a_popup(panel):
    details = command(panel, "menu:price")
    fill_price(details)

    run(panel, details, "menu:price")

    link = details.locator('dd[data-key="page"] a')
    assert link.get_attribute("href") == "https://example.test/demo"
    assert link.get_attribute("target") == "_blank"
    assert link.get_attribute("rel") == "noopener noreferrer"
    assert link.text_content() == "Abrir"
    assert panel.evaluate("window.__opened.length") == 0


def test_javascript_uri_is_text(panel):
    details = command(panel, "menu:price")
    fill_price(details, link="javascript:alert(document.cookie)")

    run(panel, details, "menu:price")

    page = details.locator('dd[data-key="page"]')
    assert page.locator("a").count() == 0
    assert page.text_content() == "javascript:alert(document.cookie)"
    assert panel.locator('a[href^="javascript"]').count() == 0


def test_a_name_with_html_is_text(panel):
    details = command(panel, "menu:price")
    evil = '<img src=x onerror="window.__xss=1">'
    fill_price(details, item=evil)

    run(panel, details, "menu:price")
    panel.wait_for_timeout(200)

    assert details.locator('dd[data-key="item"]').text_content() == evil
    assert details.locator(".cc-message").text_content().startswith(evil)
    assert details.locator(".cc-output img").count() == 0
    assert panel.evaluate("window.__xss") is None


def test_fetcher_is_used_for_every_request(panel, base):
    seen = []
    panel.on("request", lambda r: seen.append(r) if "/commands" in r.url else None)
    panel.reload()
    panel.wait_for_selector("details.cc-group")
    details = command(panel, "menu:price")
    fill_price(details)

    answer = run(panel, details, "menu:price")

    assert answer.status == 200
    assert [r.method for r in seen] == ["GET", "POST"]
    assert all(r.headers.get("x-csrf-token") == CSRF for r in seen), [(r.method, r.headers) for r in seen]


def test_401_emits_unauthorized(browser, base):
    page = open_panel(browser, base, logged_in=False)
    try:
        alert = page.locator('cohete-commands [role="alert"]')
        alert.wait_for()
        assert alert.text_content() == "Tu sesión ha caducado"
        assert page.evaluate("window.__unauthorized") == 1
        assert page.locator("#login").is_visible()
    finally:
        page.context.close()


def test_a_streaming_answer_is_not_read(panel):
    details = command(panel, "logs:follow")

    answer = run(panel, details, "logs:follow")

    assert answer.headers["content-type"].startswith("application/x-ndjson")
    assert details.locator('.cc-output [role="alert"]').text_content() == "Este comando responde en flujo: úsalo por consola"


def test_390px_no_horizontal_scroll(browser, base):
    page = open_panel(browser, base, width=390, height=844)
    try:
        page.wait_for_selector("details.cc-group")
        page.evaluate("document.querySelectorAll('details').forEach(d => d.open = true)")
        details = page.locator('details.cc-command[data-command="menu:price"]')
        fill_price(details, item="Una tapa con un nombre larguísimo-sin-espacios-que-no-cabe-en-ninguna-pantalla-de-movil-de-390")
        run(page, details, "menu:price")

        widths = page.evaluate("[document.documentElement.scrollWidth, document.documentElement.clientWidth]")
        assert widths[0] <= widths[1], widths
        heights = page.locator("button.cc-button").evaluate_all("bs => bs.map(b => b.getBoundingClientRect().height)")
        assert min(heights) >= 44, heights
        input_widths = details.locator("input:not([type=checkbox]), select").evaluate_all(
            "es => es.map(e => e.getBoundingClientRect().width / e.closest('form').getBoundingClientRect().width)")
        assert min(input_widths) > 0.99, input_widths
    finally:
        page.context.close()
