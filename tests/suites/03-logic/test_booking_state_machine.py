"""
Booking state machine — white box.

These are written from the code in allowed_booking_transitions(), not
from the interface. The interface only ever offers legal moves, so a
black-box test cannot reach the illegal ones - it would be testing the
dropdown rather than the rule.

Each case posts directly to the server, the way an attacker or a stale
browser tab would, and then checks the database rather than the page.
"""

import pytest

from support import config

pytestmark = pytest.mark.logic


def _make_booking(query, page, status="pending", deposit="not_paid"):
    """Create a booking in a known state, straight in the database.

    Driving the interface to set each one up would make these tests slow
    and would make a failure ambiguous: did the rule break, or did the
    setup?
    """
    property_id = query("SELECT id FROM properties WHERE status='published' LIMIT 1")[0]["id"]
    student_id = query(
        "SELECT id FROM users WHERE email='student@beyondthestay.test'"
    )[0]["id"]

    query(
        "INSERT INTO bookings (property_id, student_id, move_in_date, monthly_rent,"
        " deposit_amount, status, created_at)"
        f" VALUES ({property_id}, {student_id}, '2027-03-01', 5000, 5000, '{status}', NOW())"
    )
    booking_id = int(query("SELECT LAST_INSERT_ID() AS id")[0]["id"])

    query(
        "INSERT INTO deposits (booking_id, amount, status, created_at)"
        f" VALUES ({booking_id}, 5000, '{deposit}', NOW())"
    )
    return booking_id


def _force_status(page, booking_id: int, new_status: str):
    """Post a status change as an admin, bypassing the dropdown."""
    return page.evaluate(
        """async ([id, status, base]) => {
            const token = document.querySelector('input[name="csrf_token"]')?.value ?? '';
            const body = new URLSearchParams({
                csrf_token: token,
                booking_id: String(id),
                new_status: status,
            });
            const r = await fetch(base + 'admin-bookings.php', {
                method: 'POST', body, credentials: 'same-origin', redirect: 'follow',
            });
            return r.status;
        }""",
        [booking_id, new_status, config.BASE_URL + "/"],
    )


ILLEGAL = [
    ("pending", "deposit_held"),
    ("pending", "checked_in"),
    ("pending", "completed"),
    ("approved", "checked_in"),
    ("approved", "completed"),
    ("deposit_held", "completed"),
    ("rejected", "approved"),
    ("cancelled", "approved"),
    ("completed", "pending"),
]


@pytest.mark.parametrize("start,target", ILLEGAL)
def test_illegal_transition_is_refused(admin, query, start, target):
    booking_id = _make_booking(query, admin, status=start)

    admin.goto(config.url("admin-bookings.php"), wait_until=config.WAIT_UNTIL)
    _force_status(admin, booking_id, target)

    after = query(f"SELECT status FROM bookings WHERE id = {booking_id}")[0]["status"]
    assert after == start, \
        f"{start} -> {target} was allowed; the booking is now {after}"


LEGAL = [
    ("pending", "approved"),
    ("pending", "rejected"),
    ("pending", "cancelled"),
    ("approved", "cancelled"),
]


@pytest.mark.parametrize("start,target", LEGAL)
def test_legal_transition_is_applied(admin, query, start, target):
    booking_id = _make_booking(query, admin, status=start)

    admin.goto(config.url("admin-bookings.php"), wait_until=config.WAIT_UNTIL)
    _force_status(admin, booking_id, target)

    after = query(f"SELECT status FROM bookings WHERE id = {booking_id}")[0]["status"]
    assert after == target, f"{start} -> {target} was refused; still {after}"


def test_cannot_check_in_without_a_held_deposit(admin, query):
    """The bug this suite exists for.

    A booking forced to "checked in" with no deposit then told the
    student their money had been released to the landlord - money they
    had never paid.
    """
    booking_id = _make_booking(query, admin, status="deposit_held", deposit="not_paid")

    admin.goto(config.url("admin-bookings.php"), wait_until=config.WAIT_UNTIL)
    _force_status(admin, booking_id, "checked_in")

    row = query(f"SELECT status FROM bookings WHERE id = {booking_id}")[0]
    assert row["status"] == "deposit_held", \
        "a booking with no deposit was allowed to check in"


def test_checking_in_releases_the_deposit(admin, query):
    """The record must match what the student is told."""
    booking_id = _make_booking(query, admin, status="deposit_held", deposit="held")

    admin.goto(config.url("admin-bookings.php"), wait_until=config.WAIT_UNTIL)
    _force_status(admin, booking_id, "checked_in")

    deposit = query(
        f"SELECT status FROM deposits WHERE booking_id = {booking_id}"
    )[0]["status"]

    assert deposit == "released", \
        f"checked in but the deposit is still '{deposit}'"


def test_admin_override_is_audited(admin, query):
    """Money moves here. Every override must leave a trace."""
    booking_id = _make_booking(query, admin, status="pending")

    before = int(query("SELECT COUNT(*) AS n FROM audit_logs")[0]["n"])

    admin.goto(config.url("admin-bookings.php"), wait_until=config.WAIT_UNTIL)
    _force_status(admin, booking_id, "approved")

    rows = query(
        "SELECT action, details_json FROM audit_logs"
        " WHERE action = 'admin.booking_status_changed'"
        f" AND entity_id = {booking_id}"
    )

    assert rows, "the status change was not written to the audit log"
    assert "pending" in str(rows[-1]["details_json"]), \
        "the audit entry does not record what the status was before"
