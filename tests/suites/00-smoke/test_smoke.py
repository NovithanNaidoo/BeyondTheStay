"""
Smoke.
======

Is the application worth testing at all? These run first, and if any of
them fail the rest of the suite is noise - a hundred failures caused by
one dead server tells you nothing a single failure would not.
"""

import pytest

from support import config

pytestmark = pytest.mark.smoke


PUBLIC_PAGES = [
    ("index.php", "deposit"),
    ("properties.php", "home"),
    ("how-it-works.php", "deposit"),
    ("privacy.php", "privacy"),
    ("login.php", "Sign in"),
    ("register.php", "account"),
]


@pytest.mark.parametrize("path,expected", PUBLIC_PAGES)
def test_public_page_loads(page, path, expected):
    """Every public page answers 200 and contains its own content."""
    response = page.goto(config.url(path), wait_until=config.WAIT_UNTIL)

    assert response is not None, f"{path} returned no response"
    assert response.status == 200, f"{path} returned HTTP {response.status}"
    assert expected.lower() in page.content().lower(), \
        f"{path} loaded but does not mention '{expected}'"


def test_no_php_errors_on_public_pages(page):
    """A warning printed into the HTML is a failure, not a cosmetic issue.

    PHP notices leak absolute paths and line numbers to anyone looking,
    and they are the first visible sign of a bug.
    """
    problems = []

    for path, _ in PUBLIC_PAGES:
        page.goto(config.url(path), wait_until=config.WAIT_UNTIL)
        body = page.content()
        for marker in ("Fatal error", "Parse error", "Warning:", "Notice:", "Deprecated:"):
            if marker in body:
                problems.append(f"{path}: {marker}")

    assert not problems, "PHP errors rendered into pages: " + "; ".join(problems)


def test_database_is_seeded(query):
    """The installer and seeder actually ran."""
    users = query("SELECT COUNT(*) AS n FROM users")[0]["n"]
    properties = query("SELECT COUNT(*) AS n FROM properties")[0]["n"]

    assert int(users) >= 3, "the three demo accounts are missing"
    assert int(properties) >= 30, f"expected the seeded properties, found {properties}"


def test_every_role_can_sign_in(page):
    from support.pages import LoginPage

    for account in (config.STUDENT, config.LANDLORD, config.ADMIN):
        login = LoginPage(page)
        login.open()
        login.sign_in_as(account)

        assert login.is_signed_in, f"{account['email']} could not sign in"

        page.goto(config.url("logout.php"), wait_until=config.WAIT_UNTIL)


def test_unknown_page_is_not_a_server_error(page):
    """A missing page should 404, not 500."""
    response = page.goto(config.url("no-such-page.php"), wait_until=config.WAIT_UNTIL)
    assert response.status != 500, "a missing page produced a server error"
