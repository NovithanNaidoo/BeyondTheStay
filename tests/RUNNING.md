# Running the tests

## First time only

```
cd C:\xampp\htdocs\BeyondTheStay\tests
C:\xampp\php\php.exe -v                     :: check PHP is where we expect
python -m venv .venv
.venv\Scripts\activate
pip install -r requirements.txt
playwright install chromium
```

**MySQL must be running** in the XAMPP Control Panel. Apache does not
need to be — the tests start their own PHP server.

## Every run after that

```
cd C:\xampp\htdocs\BeyondTheStay\tests
.venv\Scripts\activate
pytest
```

To leave the venv: `deactivate`

## The commands worth knowing

| What you want | Command |
|---|---|
| Everything | `pytest` |
| Is it even working | `pytest -m smoke` |
| Watch it happen | `pytest -m e2e --headed --slowmo 400` |
| Just the security layer | `pytest -m security` |
| White-box rules | `pytest -m "logic or security"` |
| One file | `pytest suites/03-logic/test_booking_state_machine.py` |
| Stop at the first failure | `pytest -x` |
| An HTML report | `pytest --html=reports/report.html --self-contained-html` |

## What happens when you run it

1. `beyondthestay_test` is dropped if it exists, then created
2. `database/install.php` runs — the real installer, not a fixture
3. The migrations and `seed_properties.php` run
4. A PHP server starts on port 8099 pointed at that database
5. The tests run
6. The server stops and the database is dropped

**Your own `beyondthestay` database is never touched.** The isolation
works because the test server is started with `BTS_DB_NAME` set, and
`config.php` reads it. Apache has no such variable, so the site you
browse by hand keeps using the real database.

To keep the test database after a run so you can look at it in
phpMyAdmin:

```
set BTS_KEEP_DB=1
pytest
```

## The layers

| Folder | Kind | What it proves |
|---|---|---|
| `00-smoke` | black box | pages load, nothing fatals, accounts work |
| `01-ui` | black box | navigation, images, layout, clickability |
| `02-functional` | black box | search and filters are honest |
| `03-logic` | **white box** | the booking state machine cannot be broken |
| `04-security` | **white box** | authorisation, injection, CSRF, tampering |
| `05-e2e` | black box | the full journey across three roles |

Black box drives only what a user can see. White box is written from the
code — the state-machine and authorisation tests deliberately bypass the
interface and post straight to the server, because the interface never
offers an illegal move. Testing the dropdown is not testing the rule.

## If something goes wrong

**"Port 8099 is already in use"** — a previous run did not shut down.
Close the stray `php.exe`, or run with `set BTS_TEST_PORT=8098`.

**"install.php failed"** — MySQL is not running, or the credentials in
`app/config/config.php` are wrong.

**"php.exe not found"** — set the path: `set BTS_PHP=C:\xampp\php\php.exe`

**Every test fails at once** — read the first failure only. The rest are
almost always the same cause repeated.
