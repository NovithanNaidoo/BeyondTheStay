# BeyondTheStay — project context

Paste this into a new Claude project so a fresh conversation starts
knowing what this is. Written to be read cold, by someone who has never
seen the code.

---

## What it is

A student accommodation booking platform for South Africa, where **the
deposit is held by the platform rather than paid to the landlord**, and
released only once the student has moved in and confirmed the place
matches its listing.

The problem it exists for is real: students paying deposits for rooms
that turn out not to exist, or not to resemble the photographs.

Built by **Novithan Naidoo**. Runs locally on XAMPP. Not deployed
anywhere, not a live service, no real money ever moves.

### Where it came from

The data model — users, properties, bookings, deposits, documents, audit
logs — began as the schema for a university group project (EMERGEX,
Richfield, 2026) built with three other students. The booking state
machine and the deposit-holding design came from that work and are not
solely mine. Everything built on top is new.

The word "escrow" was deliberately removed throughout. Holding third
party money is a regulated activity in South Africa and the project
should not claim to be doing it. The user-facing term is **"deposit
protected"**; the database table is `deposits`.

---

## Running it

**Location:** `C:\xampp\htdocs\BeyondTheStay`

**URL:** `http://localhost/BeyondTheStay/public/` — note the `/public`.
Apache serves it whenever XAMPP is running. There is also
`Start BeyondTheStay.bat` on the Desktop, which starts PHP's built-in
server on port 8000 instead.

**Requirements:** XAMPP with Apache and MySQL, PHP 8.1+.

### Demo accounts

Created by the installer. Local test accounts with published passwords.

| Role | Email | Password |
|---|---|---|
| Student | student@beyondthestay.test | `Student@55` |
| Landlord | landlord@beyondthestay.test | `Landlord@55` |
| Admin | admin@beyondthestay.test | `Admin@55Secure` |

### Setup and maintenance commands

All run as `C:\xampp\php\php.exe <script>` from the project root.

| Script | What it does |
|---|---|
| `database/install.php` | Creates the database, schema, demo accounts, sample properties. **Destructive** — drops everything. |
| `database/seed_properties.php` | Adds 36 properties across 15 cities. Idempotent. |
| `database/fetch_images.php` | Downloads and caches property photographs. Takes ~4 minutes. |
| `database/test_email.php you@example.com` | Sends one test email and diagnoses failures. |
| `database/migrate_*.php` | Schema changes that post-date install.php. All idempotent. |

Migrations exist because changing `schema.sql` only affects databases
built *from* it — an existing database doesn't know the file changed.

---

## Stack and architecture

**PHP 8 + MySQL, no framework, no Composer, no dependencies.** Plain
PDO, plain sessions. The SMTP mailer and the Paystack client are both
hand-written; nothing needs installing beyond XAMPP.

```
app/
  config/
    config.php          gitignored — credentials live here
    config.example.php  committed template
  includes/
    bootstrap.php       config, db(), helpers, auth, CSRF, security headers
    header.php          page shell, nav, auth-aware
    footer.php
    mailer.php          SMTP client + email templates, no dependencies
    payments.php        Paystack client
    invoices.php        invoice numbering and rendering
  views/
    invoice-document.php   shared by the web page and the email attachment
public/                 the web root — the only folder a browser reaches
  assets/css/app.css     ~1,250 lines, tokenised, contrast documented
  assets/js/app.js       progressive enhancement only
  uploads/               gitignored, PHP execution denied by .htaccess
database/               schema, installer, seeders, migrations
tests/                  pytest + Playwright
```

`public/` is the web root deliberately. Config, credentials and includes
sit above it, unreachable over HTTP.

### Pages

**Public:** `index` `properties` `property` `how-it-works` `privacy`
`login` `register` `logout`

**Student:** `dashboard` `book` `pay` `payment-callback` `invoice`
`document`

**Landlord:** `landlord`

**Admin:** `admin` `admin-bookings` `admin-booking` `admin-student`
`reports`

**Machine:** `webhook-paystack`

---

## Database

Eleven tables: `users` `properties` `property_media` `bookings`
`deposits` `user_documents` `audit_logs` `support_tickets`
`ticket_messages` `invoices` `sent_emails`

Design decisions worth knowing:

- **`bookings.status`** moves `pending → approved → deposit_held →
  checked_in → completed`, with `rejected` and `cancelled` as exits.
  Enforced in code by `allowed_booking_transitions()` in bootstrap.php.
- **`deposits`** holds the money's state separately: `not_paid → held →
  released`, or `refunded`. One row per booking, enforced by a unique
  key.
- **`invoices`** freeze the amounts and the billed-to name at issue. An
  invoice records what was charged on a day; if rent changes later, the
  issued document must not change with it. Numbers are sequential
  (`BTS-INV-0001`), never reused, taken from the highest issued rather
  than a row count — a voided invoice keeps its number.
- **`sent_emails`** stores the full body, not just the subject. When
  someone says the invoice was wrong, the question is what was actually
  sent, not what today's template would produce.
- **`support_tickets`** keeps status on the ticket, not the last
  message, because "who is this waiting on" belongs to the issue.
  `ticket_messages.is_internal` marks staff-only notes.
- **`property_media`** records `source`, `attribution` and `source_url`.
  Stock licences require credit, and a column is the only way to still
  have it at render time.
- **`audit_logs`** records who did what. Money moves here.

---

## What works

- Registration, login, sessions, three roles, server-side authorisation
- 36 properties across 15 South African cities near real institutions
- Search and filter by city, budget, NSFAS accreditation, instant book
- Booking request → landlord approve/decline → deposit → check-in →
  release, enforced as a state machine
- **Paystack test mode**: hosted checkout, server-side verification on
  return, amount reconciliation, signed idempotent webhook
- Numbered invoices, viewable and printable, attachable to email
- **Hand-written SMTP mailer**, every send recorded, status-change
  emails sent automatically
- Document upload, admin review, secure serving with ownership checks
- Admin: all bookings searchable, full student records, status
  overrides, audit log
- Student dashboard: at-a-glance figures, a computed "next step",
  bookings, invoices, profile, suggestions
- **Photographs fetched from Openverse** (no API key) or Pexels (key),
  cached locally, attribution recorded

## What does not

- **Support tickets**: tables exist, no pages use them
- **No email verification, no password reset**
- **Login throttling is bypassable** — `enforce_login_throttle()` counts
  attempts in `$_SESSION`; not sending a cookie resets the count. Needs
  to key on IP and email in a table.
- **Landlords cannot add properties** through the interface
- **No refund flow** — the status exists, nothing triggers it
- **`walk_minutes()` is a stub returning null**, deliberately, rather
  than inventing a distance to campus
- Students cannot edit their own details

---

## Credentials

All in `app/config/config.php`, which is **gitignored**. Never commit
it. `config.example.php` is the committed template.

| Setting | Notes |
|---|---|
| `db` | XAMPP defaults: `root`, blank password |
| `mail` | Gmail SMTP, needs a Google **app password** (not the account password), 2-Step Verification required. `username` and `from_email` must match. |
| `payments` | Paystack **test** keys only, `sk_test_` / `pk_test_` |
| `images.api_key` | Optional Pexels key; blank falls back to Openverse |

---

## Testing

`tests/` — Python, pytest, Playwright. **44 test functions**, six
layers. Full instructions in `tests/RUNNING.md`.

```
cd C:\xampp\htdocs\BeyondTheStay\tests
.venv\Scripts\activate
pytest
```

| Folder | Kind | Covers |
|---|---|---|
| `00-smoke` | black box | pages load, no PHP errors, accounts work |
| `01-ui` | black box | navigation, images, layout, clickability |
| `02-functional` | black box | search and filters are honest |
| `03-logic` | **white box** | the booking state machine |
| `04-security` | **white box** | authorisation, injection, CSRF, tampering |
| `05-e2e` | black box | full journey across three roles |

The suite creates `beyondthestay_test`, runs the real installer into it,
starts its own PHP server on port **8099** pointed at it, and drops the
database afterwards. The isolation works because that server is started
with `BTS_DB_NAME` set and `config.php` reads it; Apache has no such
variable, so the site you browse by hand is never touched.

White-box tests deliberately bypass the interface and POST straight to
the server, because the interface only ever offers legal moves —
testing the dropdown is not testing the rule.

---

## Conventions

- **Comments explain why, not what.** Especially where something looks
  wrong but is deliberate.
- **Every security control is verified, not assumed** — there is a test
  for the uploads folder refusing to execute PHP, and for the headers.
- **Authorisation is checked against the record's owner**, never an id
  in the URL. Unauthorised access returns **404, not 403**: "this exists
  but is not yours" confirms it exists.
- **Money and status are checked together.** A page must never describe
  a payment from the booking status alone.
- **Colour is never the only signal** — status pills carry words.
- **Contrast is measured and stated inline** in the CSS. Where a brand
  colour fails WCAG AA there is a darker sibling for text.
- `app.css` is tokenised: `:root` is the brand swap point and nothing
  below it hard-codes a colour.

---

## Bugs found and fixed, worth not reintroducing

1. **A booking could be forced to "checked in" with no deposit paid**,
   and the dashboard then told the student their money had been released
   to the landlord. Fixed with the state machine, and by deriving every
   status sentence from the booking *and* the deposit.
2. **`nsfas=""` filtered everything.** The home page's "Any" option
   submits an empty string; the filter used `isset()`, which is true for
   `""`.
3. **The booking button was unclickable.** The gallery reused a class
   defined as `position:absolute; inset:0`, laying an invisible sheet
   over the page.
4. **Password fields overflowed their card** — the stylesheet listed
   `text`, `email`, `tel`, `date` but not `password`.
5. **Duplicate photographs across properties** — eight search phrases
   over four result pages could not cover 36 properties.
6. **A CHECK constraint name collided** — MySQL requires them unique per
   database, not per table.
