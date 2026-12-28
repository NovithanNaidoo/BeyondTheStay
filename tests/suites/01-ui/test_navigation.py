"""
Navigation and rendering — black box.
"""

import pytest

from support import config
from support.pages import BasePage, LoginPage

pytestmark = pytest.mark.ui


def test_header_links_work_signed_out(page):
    page.goto(config.url("index.php"), wait_until=config.WAIT_UNTIL)

    for label in ("Find a home", "How it works"):
        page.click(f'.site-nav a:has-text("{label}")')
        page.wait_for_load_state(config.WAIT_UNTIL)
        assert "Fatal error" not in page.content()
        page.goto(config.url("index.php"), wait_until=config.WAIT_UNTIL)


def test_signed_out_header_offers_sign_in(page):
    page.goto(config.url("index.php"), wait_until=config.WAIT_UNTIL)
    assert page.locator('a[href*="login.php"]').count() > 0
    assert page.locator('a[href*="logout.php"]').count() == 0


def test_signed_in_header_offers_sign_out(student):
    assert BasePage(student).is_signed_in


def test_home_page_figures_come_from_the_database(page, query):
    """The landing page must not claim numbers the data does not support."""
    page.goto(config.url("index.php"), wait_until=config.WAIT_UNTIL)

    shown = page.locator(".trust__item dd").first.inner_text()
    shown_n = int("".join(c for c in shown if c.isdigit()))

    actual = int(query(
        "SELECT COUNT(*) AS n FROM properties WHERE status = 'published'"
    )[0]["n"])

    assert shown_n == actual, f"page claims {shown_n} homes, database has {actual}"


def test_listing_images_are_not_broken(page):
    """Every image must actually load.

    naturalWidth is 0 for an image the browser failed to fetch, which is
    the only reliable way to catch a broken src - the element is present
    either way.
    """
    page.goto(config.url("properties.php"), wait_until=config.WAIT_UNTIL)
    page.wait_for_load_state("networkidle")

    broken = page.evaluate("""
        () => Array.from(document.querySelectorAll('.listing-card img'))
                   .filter(img => img.complete && img.naturalWidth === 0)
                   .map(img => img.getAttribute('src'))
    """)

    assert not broken, f"broken images: {broken}"


def test_booking_button_is_actually_clickable(page):
    """Regression.

    The gallery once used a class defined as position:absolute; inset:0,
    which laid an invisible sheet over the page and swallowed clicks on
    the booking button. The button looked perfect and did nothing.
    """
    page.goto(config.url("properties.php"), wait_until=config.WAIT_UNTIL)
    page.locator(".listing-card__name a").first.click()
    page.wait_for_load_state(config.WAIT_UNTIL)

    button = page.locator('a[href*="book.php"], a[href*="register.php"]').first
    assert button.count() > 0, "no call to action on the property page"

    box = button.bounding_box()
    assert box, "the button has no position on the page"

    topmost = page.evaluate(
        "([x, y]) => { const el = document.elementFromPoint(x, y);"
        " return el ? el.outerHTML.slice(0, 80) : null; }",
        [box["x"] + box["width"] / 2, box["y"] + box["height"] / 2],
    )

    assert topmost and ("href" in topmost), \
        f"something is covering the button; the top element is: {topmost}"


def test_mobile_layout_has_no_horizontal_scroll(page):
    page.set_viewport_size({"width": 375, "height": 812})

    for path in ("index.php", "properties.php", "login.php"):
        page.goto(config.url(path), wait_until=config.WAIT_UNTIL)
        overflow = page.evaluate(
            "() => document.documentElement.scrollWidth - document.documentElement.clientWidth"
        )
        assert overflow <= 1, f"{path} scrolls sideways by {overflow}px on a phone"
