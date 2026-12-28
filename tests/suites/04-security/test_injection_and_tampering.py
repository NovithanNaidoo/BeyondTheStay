"""
Injection, CSRF and tampering — white box.
"""

import pytest

from support import config

pytestmark = pytest.mark.security


SQLI = [
    "' OR '1'='1",
    "'; DROP TABLE bookings; --",
    "' UNION SELECT NULL,NULL,NULL--",
    "admin'--",
]


@pytest.mark.parametrize("payload", SQLI)
def test_search_is_not_injectable(page, payload, query):
    """Prepared statements should make this inert.

    Checking the tables still exist afterwards matters as much as
    checking the page did not error - a successful DROP would otherwise
    only surface in a later, unrelated test.
    """
    page.goto(config.url(f"properties.php?q={payload}"), wait_until=config.WAIT_UNTIL)

    body = page.content()
    assert "SQLSTATE" not in body, f"a database error leaked for: {payload}"
    assert "You have an error in your SQL syntax" not in body

    assert query("SELECT COUNT(*) AS n FROM bookings"), "the bookings table is gone"


@pytest.mark.parametrize("payload", SQLI)
def test_login_is_not_injectable(page, payload):
    from support.pages import LoginPage, BasePage

    login = LoginPage(page)
    login.open()
    login.sign_in(payload, payload)

    assert not BasePage(page).is_signed_in, f"signed in with: {payload}"


def test_reflected_script_is_escaped(page):
    """The search term is echoed back into the page."""
    payload = "<script>window.__xss = 1</script>"
    page.goto(config.url(f"properties.php?q={payload}"), wait_until=config.WAIT_UNTIL)

    assert page.evaluate("() => window.__xss === undefined"), \
        "injected script executed"
    assert "<script>window.__xss" not in page.content(), \
        "the payload was written into the page unescaped"


def test_stored_script_in_a_booking_message_is_escaped(student, admin, query):
    """A message typed by a student is rendered to an administrator.

    That is the dangerous direction: the attacker controls the input and
    a privileged user views it.
    """
    property_id = query("SELECT id FROM properties WHERE status='published' LIMIT 1")[0]["id"]
    student_id = query("SELECT id FROM users WHERE email='student@beyondthestay.test'")[0]["id"]

    payload = "<img src=x onerror=\"window.__stored=1\">"
    query(
        "INSERT INTO bookings (property_id, student_id, move_in_date, monthly_rent,"
        " deposit_amount, message, status, created_at) VALUES"
        f" ({property_id}, {student_id}, '2027-04-01', 1000, 1000, '{payload}', 'pending', NOW())"
    )
    booking_id = int(query("SELECT LAST_INSERT_ID() AS id")[0]["id"])

    admin.goto(config.url(f"admin-booking.php?id={booking_id}"),
               wait_until=config.WAIT_UNTIL)

    assert admin.evaluate("() => window.__stored === undefined"), \
        "a stored payload executed in the admin view"


def test_a_form_without_a_token_is_rejected(student):
    """CSRF.

    Posting without the token must fail. Without this, any page the
    student visits can make requests to the application as them.
    """
    status = student.evaluate(
        """async (base) => {
            const body = new URLSearchParams({ action: 'simulate_deposit', booking_id: '1' });
            const r = await fetch(base + 'dashboard.php', {
                method: 'POST', body, credentials: 'same-origin', redirect: 'manual',
            });
            return r.status;
        }""",
        config.BASE_URL + "/",
    )

    assert status in (419, 0, 403), f"a token-less POST returned {status}"


def test_a_form_with_a_wrong_token_is_rejected(student):
    status = student.evaluate(
        """async (base) => {
            const body = new URLSearchParams({
                csrf_token: 'not-the-real-token',
                action: 'simulate_deposit',
                booking_id: '1',
            });
            const r = await fetch(base + 'dashboard.php', {
                method: 'POST', body, credentials: 'same-origin', redirect: 'manual',
            });
            return r.status;
        }""",
        config.BASE_URL + "/",
    )

    assert status in (419, 0, 403), f"a forged token returned {status}"


def test_uploads_folder_will_not_execute_php(page):
    """.htaccess denies execution. Verified rather than assumed."""
    response = page.goto(config.url("uploads/probe.php"), wait_until=config.WAIT_UNTIL)
    assert response.status in (403, 404)


def test_config_is_not_reachable_over_http(page):
    """It holds the database password, the mail password and the gateway key."""
    for path in ("../app/config/config.php", "app/config/config.php", "config.php"):
        response = page.goto(config.url(path), wait_until=config.WAIT_UNTIL)
        body = page.content()
        assert "secret_key" not in body and "password" not in body.lower() or \
               response.status in (403, 404), \
            f"configuration was served at {path}"


def test_security_headers_are_present(page):
    response = page.goto(config.url("index.php"), wait_until=config.WAIT_UNTIL)
    headers = {k.lower(): v for k, v in response.headers.items()}

    assert headers.get("x-content-type-options") == "nosniff"
    assert headers.get("x-frame-options") == "DENY"
    assert "content-security-policy" in headers
