"""
Standing the application up for a test run.
===========================================

Creates the test database, installs the schema into it, seeds it, starts
a PHP server pointed at it, and tears all of that down afterwards.

Running the real installer rather than loading a SQL dump is deliberate:
if `database/install.php` is broken, every test should fail loudly at
the start rather than the suite quietly testing a stale fixture.
"""

from __future__ import annotations

import os
import socket
import subprocess
import time
import urllib.error
import urllib.request
from pathlib import Path

from . import config


def _php_env() -> dict[str, str]:
    """Environment for every PHP process we start.

    BTS_DB_NAME is the whole isolation mechanism: config.php reads it and
    connects to the test database instead of the real one.
    """
    env = os.environ.copy()
    env["BTS_DB_NAME"] = config.DB_NAME
    return env


def run_php(script: Path, *args: str, check: bool = True) -> subprocess.CompletedProcess:
    """Run a PHP script against the test database."""
    result = subprocess.run(
        [config.PHP_BIN, str(script), *args],
        cwd=str(config.APP_DIR),
        env=_php_env(),
        capture_output=True,
        text=True,
        timeout=180,
    )

    if check and result.returncode != 0:
        raise RuntimeError(
            f"{script.name} failed (exit {result.returncode})\n"
            f"--- stdout ---\n{result.stdout}\n--- stderr ---\n{result.stderr}"
        )

    return result


def run_sql(statement: str) -> None:
    """Execute one statement against the MySQL server, not a database.

    Used only to create and drop the test database. Everything else goes
    through the application's own installer.

    PHP is used as the client rather than the `mysql` command, because
    XAMPP does not put mysql.exe on PATH and the tests would then need a
    second thing configured correctly before they could run at all.
    """
    php = (
        "<?php "
        f"$p = new PDO('mysql:host={config.DB_HOST};port={config.DB_PORT}', "
        f"'{config.DB_USER}', '{config.DB_PASSWORD}', "
        "[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); "
        f"$p->exec({_php_string(statement)});"
    )

    result = subprocess.run(
        [config.PHP_BIN, "-r", php.removeprefix("<?php ")],
        capture_output=True,
        text=True,
        timeout=60,
    )

    if result.returncode != 0:
        raise RuntimeError(
            f"SQL failed: {statement}\n{result.stdout}\n{result.stderr}"
        )


def _php_string(value: str) -> str:
    """Quote a string for embedding in PHP source."""
    return "'" + value.replace("\\", "\\\\").replace("'", "\\'") + "'"


def create_database() -> None:
    """A clean database, every run.

    Dropped first: a previous run that crashed leaves one behind, and
    tests starting from leftover data are tests that pass or fail for
    reasons nobody can reproduce.
    """
    run_sql(f"DROP DATABASE IF EXISTS `{config.DB_NAME}`")
    run_sql(
        f"CREATE DATABASE `{config.DB_NAME}` "
        "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    )


def drop_database() -> None:
    if config.KEEP_DB:
        print(f"\nBTS_KEEP_DB=1 — leaving {config.DB_NAME} in place for inspection.")
        return
    run_sql(f"DROP DATABASE IF EXISTS `{config.DB_NAME}`")


def install_schema() -> None:
    """Run the application's own installer and seeders."""
    database = config.APP_DIR / "database"

    run_php(database / "install.php")

    # Migrations that post-date install.php. Each is idempotent, so a
    # fresh install simply reports there is nothing to do.
    for migration in (
        "migrate_add_invoices.php",
        "migrate_add_openverse_source.php",
        "migrate_add_gateway_columns.php",
    ):
        path = database / migration
        if path.exists():
            run_php(path, check=False)

    run_php(database / "seed_properties.php")


def _port_open(host: str, port: int) -> bool:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as sock:
        sock.settimeout(0.4)
        return sock.connect_ex((host, port)) == 0


def start_server() -> subprocess.Popen:
    """Start PHP's built-in server on the test port.

    Its own server, not Apache: Apache reads config.php without
    BTS_DB_NAME and would happily run the tests against the real
    database.
    """
    if _port_open(config.HOST, config.PORT):
        raise RuntimeError(
            f"Port {config.PORT} is already in use. Something else is listening "
            f"there - stop it, or set BTS_TEST_PORT to a free port."
        )

    process = subprocess.Popen(
        [
            config.PHP_BIN,
            "-S", f"{config.HOST}:{config.PORT}",
            "-t", str(config.PUBLIC_DIR),
        ],
        cwd=str(config.APP_DIR),
        env=_php_env(),
        stdout=subprocess.DEVNULL,
        stderr=subprocess.DEVNULL,
    )

    # Wait for it to answer rather than sleeping a fixed amount. A fixed
    # sleep is either too short on a slow machine or wasted on a fast one.
    deadline = time.time() + 20
    while time.time() < deadline:
        if process.poll() is not None:
            raise RuntimeError("The PHP test server exited immediately after starting.")
        try:
            with urllib.request.urlopen(config.url("index.php"), timeout=2) as response:
                if response.status < 500:
                    return process
        except (urllib.error.URLError, OSError):
            time.sleep(0.3)

    process.terminate()
    raise RuntimeError(f"The test server did not respond at {config.BASE_URL} within 20s.")


def stop_server(process: subprocess.Popen) -> None:
    if process.poll() is not None:
        return
    process.terminate()
    try:
        process.wait(timeout=10)
    except subprocess.TimeoutExpired:
        process.kill()
