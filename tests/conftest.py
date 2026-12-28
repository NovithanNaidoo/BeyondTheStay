"""
Shared fixtures.
================

The session fixture builds the whole environment once: a fresh database,
the real installer, the seeders, and a PHP server pointed at it. Every
test then runs against a known starting state.

Tests that change data create their own records rather than relying on
the seed. A test that depends on "the first booking in the list" passes
alone and fails in a suite, for reasons that take an afternoon to find.
"""

from __future__ import annotations

import sys
import uuid
from pathlib import Path

import pytest

sys.path.insert(0, str(Path(__file__).resolve().parent))

from support import config, harness  # noqa: E402
from support.pages import LoginPage  # noqa: E402


# ═══════════════════════════════════════════════════════════════════════
# Environment
# ═══════════════════════════════════════════════════════════════════════

@pytest.fixture(scope="session", autouse=True)
def application():
    """A clean database and a server, for the whole run."""
    print(f"\n  Creating {config.DB_NAME} ...")
    harness.create_database()

    print("  Installing the schema and seeding ...")
    harness.install_schema()

    print(f"  Starting the test server on {config.BASE_URL} ...")
    server = harness.start_server()
    print("  Ready.\n")

    yield

    print("\n  Stopping the server ...")
    harness.stop_server(server)
    harness.drop_database()


@pytest.fixture(scope="session")
def browser_context_args(browser_context_args):
    """Give the browser a sane viewport and no recorded video by default."""
    return {
        **browser_context_args,
        "viewport": {"width": 1366, "height": 900},
        "ignore_https_errors": True,
    }


@pytest.fixture(autouse=True)
def _timeouts(page):
    page.set_default_timeout(config.TIMEOUT_MS)
    page.set_default_navigation_timeout(config.TIMEOUT_MS)


# ═══════════════════════════════════════════════════════════════════════
# Signed-in roles
# ═══════════════════════════════════════════════════════════════════════

@pytest.fixture
def student(page):
    LoginPage(page).open()
    LoginPage(page).sign_in_as(config.STUDENT)
    return page


@pytest.fixture
def landlord(page):
    LoginPage(page).open()
    LoginPage(page).sign_in_as(config.LANDLORD)
    return page


@pytest.fixture
def admin(page):
    LoginPage(page).open()
    LoginPage(page).sign_in_as(config.ADMIN)
    return page


# ═══════════════════════════════════════════════════════════════════════
# Data
# ═══════════════════════════════════════════════════════════════════════

@pytest.fixture
def unique_email() -> str:
    """An address no previous run has used.

    Registration enforces a unique email, so a hard-coded one passes the
    first time and fails ever after - the classic test that only works
    on a clean machine.
    """
    return f"test-{uuid.uuid4().hex[:12]}@beyondthestay.test"


@pytest.fixture
def unique_student_number() -> str:
    return str(uuid.uuid4().int)[:9]


@pytest.fixture
def query():
    """Run a read-only query against the test database.

    This is what makes the white-box tests possible: checking that the
    interface said the right thing is black-box, checking that the row
    actually changed is not.
    """
    def run(sql: str) -> list[dict]:
        php = (
            f"$p = new PDO('mysql:host={config.DB_HOST};port={config.DB_PORT};"
            f"dbname={config.DB_NAME}', '{config.DB_USER}', '{config.DB_PASSWORD}', "
            "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, "
            "PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]); "
            f"echo json_encode($p->query({_php_str(sql)})->fetchAll());"
        )

        import json
        import subprocess

        result = subprocess.run(
            [config.PHP_BIN, "-r", php],
            capture_output=True, text=True, timeout=30,
        )

        if result.returncode != 0:
            raise RuntimeError(f"Query failed: {sql}\n{result.stderr}")

        return json.loads(result.stdout or "[]")

    return run


def _php_str(value: str) -> str:
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


# ═══════════════════════════════════════════════════════════════════════
# Reporting
# ═══════════════════════════════════════════════════════════════════════

def pytest_html_report_title(report):  # pragma: no cover - cosmetic
    report.title = "BeyondTheStay — automated test report"


def pytest_configure(config_):  # pragma: no cover - cosmetic
    config_.addinivalue_line("markers", "smoke: the suite is worth running at all")
    config_.addinivalue_line("markers", "ui: rendering and navigation")
    config_.addinivalue_line("markers", "functional: a feature does what it claims")
    config_.addinivalue_line("markers", "logic: rules and calculations, checked in the database")
    config_.addinivalue_line("markers", "security: authorisation, injection, tampering")
    config_.addinivalue_line("markers", "e2e: a complete journey across roles")
