"""
Test configuration.
===================

Every value can be overridden with an environment variable, so the same
suite runs on another machine without editing a file.

THE TEST DATABASE

The suite never touches the database you demo with. It creates
`beyondthestay_test`, installs the schema into it, runs against it, and
drops it afterwards.

That isolation only works because the tests start their own PHP server
with BTS_DB_NAME set in its environment. Apache cannot be used for this:
it reads config.php with no such variable and would connect to the real
database. So the harness runs `php -S` on its own port.
"""

from __future__ import annotations

import os
from pathlib import Path


def _env(name: str, default: str) -> str:
    value = os.environ.get(name, "").strip()
    return value or default


# ── Where the application lives ──────────────────────────────────────
# tests/support/config.py -> tests/ -> BeyondTheStay/
APP_DIR: Path = Path(__file__).resolve().parents[2]
PUBLIC_DIR: Path = APP_DIR / "public"

#: PHP executable. XAMPP's default location on Windows.
PHP_BIN: str = _env("BTS_PHP", r"C:\xampp\php\php.exe")

# ── The server the tests drive ───────────────────────────────────────
#: Deliberately not 80 or 8000. Apache may be on one and a hand-started
#: server on the other; colliding with either gives confusing failures
#: where tests hit an application with different data.
HOST: str = _env("BTS_TEST_HOST", "127.0.0.1")
PORT: int = int(_env("BTS_TEST_PORT", "8099"))
BASE_URL: str = f"http://{HOST}:{PORT}"

# ── The test database ────────────────────────────────────────────────
DB_NAME: str = _env("BTS_TEST_DB", "beyondthestay_test")
DB_HOST: str = _env("BTS_DB_HOST", "127.0.0.1")
DB_PORT: int = int(_env("BTS_DB_PORT", "3306"))
DB_USER: str = _env("BTS_DB_USER", "root")
DB_PASSWORD: str = os.environ.get("BTS_DB_PASSWORD", "")  # XAMPP default is blank

#: Set BTS_KEEP_DB=1 to leave the database behind after a run, so a
#: failure can be inspected in phpMyAdmin.
KEEP_DB: bool = os.environ.get("BTS_KEEP_DB", "") == "1"

# ── Browser behaviour ────────────────────────────────────────────────
#: domcontentloaded, not load. Waiting for `load` waits for every image,
#: and these pages carry photographs - on a cold cache that is the
#: difference between a two second test and a timeout.
WAIT_UNTIL: str = _env("BTS_WAIT_UNTIL", "domcontentloaded")
TIMEOUT_MS: int = int(_env("BTS_TIMEOUT_MS", "15000"))

# ── Seeded accounts, created by database/install.php ─────────────────
STUDENT = {"email": "student@beyondthestay.test", "password": "Student@55"}
LANDLORD = {"email": "landlord@beyondthestay.test", "password": "Landlord@55"}
ADMIN = {"email": "admin@beyondthestay.test", "password": "Admin@55Secure"}


def url(path: str = "") -> str:
    """Absolute URL for a page.

    The test server is rooted at public/, so paths have no
    /BeyondTheStay/public prefix - unlike the Apache URLs you use by
    hand. The application works out its own prefix at runtime, which is
    what makes both work.
    """
    return f"{BASE_URL}/{path.lstrip('/')}"
