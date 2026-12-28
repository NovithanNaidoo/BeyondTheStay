"""
The whole journey, across three roles.
======================================

Register as a new student, request a room, approve it as the landlord,
pay the deposit, confirm check-in, and verify the money moved exactly
once. Each step checks the database as well as the page, because the
screen saying "paid" and the row saying "paid" are different claims.

This is the test that would have caught every serious bug found in this
project so far.
"""

import datetime as dt
import uuid

import pytest

from support import config
from support.pages import (
    BookingPage,
    DashboardPage,
    LandlordPage,
    LoginPage,
    PropertiesPage,
    PropertyPage,
    RegisterPage,
)

pytestmark = pytest.mark.e2e


def _future_date(days: int = 45) -> str:
    return (dt.date.today() + dt.timedelta(days=days)).isoformat()


def test_student_books_pays_and_checks_in(page, query, unique_email, unique_student_number):
    move_in = _future_date()
    password = "Journey@2027x"

    # ── 1. Register ──────────────────────────────────────────────────
    register = RegisterPage(page)
    register.open()
    register.register(
        first="Journey", last="Tester",
        email=unique_email, phone="0820000111",
        password=password, student_number=unique_student_number,
    )

    rows = query(f"SELECT id, role FROM users WHERE email = '{unique_email}'")
    assert rows, "the account was not created"
    assert rows[0]["role"] == "student"
    student_id = int(rows[0]["id"])

    # ── 2. Find a room and request it ────────────────────────────────
    properties = PropertiesPage(page)
    properties.open()
    assert properties.card_count > 0
    properties.open_first()

    detail = PropertyPage(page)
    assert detail.has_book_button, "a signed-in student sees no way to book"
    detail.start_booking()

    BookingPage(page).submit(move_in, "Automated end-to-end test.")

    bookings = query(
        f"SELECT id, status FROM bookings WHERE student_id = {student_id}"
    )
    assert len(bookings) == 1, f"expected one booking, found {len(bookings)}"
    booking_id = int(bookings[0]["id"])
    assert bookings[0]["status"] == "pending"

    # A deposit row must exist from the moment the booking does.
    deposit = query(f"SELECT status FROM deposits WHERE booking_id = {booking_id}")
    assert deposit, "no deposit record was created with the booking"
    assert deposit[0]["status"] == "not_paid"

    # ── 3. The landlord approves ─────────────────────────────────────
    page.goto(config.url("logout.php"), wait_until=config.WAIT_UNTIL)
    LoginPage(page).open()
    LoginPage(page).sign_in_as(config.LANDLORD)

    landlord = LandlordPage(page)
    landlord.open()
    landlord.approve_first()

    status = query(f"SELECT status FROM bookings WHERE id = {booking_id}")[0]["status"]
    assert status == "approved", f"after approval the booking is '{status}'"

    # ── 4. The student pays ──────────────────────────────────────────
    page.goto(config.url("logout.php"), wait_until=config.WAIT_UNTIL)
    LoginPage(page).open()
    LoginPage(page).sign_in(unique_email, password)

    dashboard = DashboardPage(page)
    dashboard.open()
    assert "deposit" in dashboard.next_step_text.lower(), \
        "the dashboard does not prompt for payment after approval"

    dashboard.pay_first_booking()

    row = query(
        "SELECT b.status, d.status AS deposit_status, d.reference_code"
        f" FROM bookings b JOIN deposits d ON d.booking_id = b.id WHERE b.id = {booking_id}"
    )[0]

    assert row["status"] == "deposit_held"
    assert row["deposit_status"] == "held"
    assert row["reference_code"], "no payment reference was recorded"

    # ── 5. Check in, releasing the deposit ───────────────────────────
    dashboard.open()
    dashboard.confirm_checkin()

    row = query(
        "SELECT b.status, b.checked_in_at, d.status AS deposit_status, d.released_at"
        f" FROM bookings b JOIN deposits d ON d.booking_id = b.id WHERE b.id = {booking_id}"
    )[0]

    assert row["status"] == "checked_in"
    assert row["deposit_status"] == "released"
    assert row["checked_in_at"], "check-in was not timestamped"
    assert row["released_at"], "the release was not timestamped"

    # ── 6. The money moved once, and only once ───────────────────────
    count = int(query(
        f"SELECT COUNT(*) AS n FROM deposits WHERE booking_id = {booking_id}"
    )[0]["n"])
    assert count == 1, f"{count} deposit rows exist for one booking"

    # ── 7. It is all on the record ───────────────────────────────────
    actions = [r["action"] for r in query(
        f"SELECT action FROM audit_logs WHERE entity_id = {booking_id}"
        " AND entity_type = 'booking'"
    )]
    assert any("deposit" in a for a in actions), \
        f"no deposit movement in the audit log; found {actions}"


def test_a_declined_booking_charges_nothing(page, query, unique_email, unique_student_number):
    password = "Declined@2027x"

    register = RegisterPage(page)
    register.open()
    register.register(
        first="Declined", last="Tester",
        email=unique_email, phone="0820000112",
        password=password, student_number=unique_student_number,
    )
    student_id = int(query(f"SELECT id FROM users WHERE email='{unique_email}'")[0]["id"])

    properties = PropertiesPage(page)
    properties.open()
    properties.open_first()
    PropertyPage(page).start_booking()
    BookingPage(page).submit(_future_date(60))

    booking_id = int(query(
        f"SELECT id FROM bookings WHERE student_id = {student_id}"
    )[0]["id"])

    page.goto(config.url("logout.php"), wait_until=config.WAIT_UNTIL)
    LoginPage(page).open()
    LoginPage(page).sign_in_as(config.LANDLORD)
    LandlordPage(page).open()
    LandlordPage(page).decline_first()

    row = query(
        "SELECT b.status, d.status AS deposit_status"
        f" FROM bookings b JOIN deposits d ON d.booking_id = b.id WHERE b.id = {booking_id}"
    )[0]

    assert row["status"] == "rejected"
    assert row["deposit_status"] == "not_paid", \
        "a declined booking shows a deposit as paid"
