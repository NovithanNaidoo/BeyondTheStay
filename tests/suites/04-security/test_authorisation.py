"""
Authorisation — white box.

Written from the code: each test targets a specific check in a specific
file. Nothing here is reachable by clicking, which is the point. The
interface hides what you may not do; these tests ask for it anyway.
"""

import pytest

from support import config
from support.pages import LoginPage

pytestmark = pytest.mark.security


ADMIN_ONLY = ["admin.php", "admin-bookings.php", "admin-student.php?id=1", "reports.php"]


@pytest.mark.parametrize("path", ADMIN_ONLY)
def test_student_cannot_reach_admin_pages(student, path):
    response = student.goto(config.url(path), wait_until=config.WAIT_UNTIL)

    assert response.status in (403, 404), \
        f"a student got HTTP {response.status} from {path}"
    assert "Platform assurance" not in student.content(), \
        f"{path} rendered admin content to a student"


@pytest.mark.parametrize("path", ADMIN_ONLY + ["dashboard.php", "landlord.php"])
def test_signed_out_visitor_is_sent_to_sign_in(page, path):
    page.goto(config.url(path), wait_until=config.WAIT_UNTIL)

    assert "login.php" in page.url or page.locator("#password").count() > 0, \
        f"{path} was reachable without signing in"


def test_student_cannot_reach_the_landlord_area(student):
    response = student.goto(config.url("landlord.php"), wait_until=config.WAIT_UNTIL)
    assert response.status in (403, 404)


def test_landlord_cannot_reach_the_student_dashboard(landlord):
    response = landlord.goto(config.url("dashboard.php"), wait_until=config.WAIT_UNTIL)
    assert response.status in (403, 404)


def test_a_student_cannot_open_another_students_invoice(page, query, student):
    """Insecure direct object reference.

    invoice.php checks ownership against the row's student_id. Changing
    the id in the URL must not reveal someone else's financial record.
    """
    rows = query(
        "SELECT i.id FROM invoices i"
        " JOIN users u ON u.id = i.student_id"
        " WHERE u.email <> 'student@beyondthestay.test' LIMIT 1"
    )
    if not rows:
        pytest.skip("no invoice belonging to another student to attempt")

    response = student.goto(
        config.url(f"invoice.php?id={rows[0]['id']}"), wait_until=config.WAIT_UNTIL
    )
    assert response.status == 404, \
        f"another student's invoice returned HTTP {response.status}"


def test_a_student_cannot_open_another_users_document(student, query):
    """The same check on document.php, which serves identity evidence."""
    rows = query(
        "SELECT d.id FROM user_documents d"
        " JOIN users u ON u.id = d.user_id"
        " WHERE u.email <> 'student@beyondthestay.test' LIMIT 1"
    )
    if not rows:
        pytest.skip("no document belonging to another user to attempt")

    response = student.goto(
        config.url(f"document.php?id={rows[0]['id']}"), wait_until=config.WAIT_UNTIL
    )
    assert response.status == 404


def test_a_student_cannot_pay_for_someone_elses_booking(student, query):
    """pay.php matches the booking against the signed-in student."""
    rows = query(
        "SELECT b.id FROM bookings b JOIN users u ON u.id = b.student_id"
        " WHERE u.email <> 'student@beyondthestay.test' LIMIT 1"
    )
    if not rows:
        pytest.skip("no booking belonging to another student")

    response = student.goto(
        config.url(f"pay.php?booking_id={rows[0]['id']}"), wait_until=config.WAIT_UNTIL
    )
    assert response.status in (403, 404) or "dashboard" in student.url, \
        "a student reached the payment page for someone else's booking"


def test_password_hashes_never_reach_the_browser(admin, query):
    """admin-student.php deliberately never selects password_hash."""
    student_id = query(
        "SELECT id FROM users WHERE email='student@beyondthestay.test'"
    )[0]["id"]

    admin.goto(config.url(f"admin-student.php?id={student_id}"),
               wait_until=config.WAIT_UNTIL)

    body = admin.content()
    assert "$2y$" not in body, "a bcrypt hash was rendered into the page"
    assert "password_hash" not in body.lower()
