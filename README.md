# BeyondTheStay

Student accommodation booking with the deposit protected until check-in.

A student finds a room, requests it, the landlord accepts, and the deposit
is held — not handed over — until the student has actually moved in and
confirmed the place is what was advertised. Only then is the money
released. The problem it exists for is a real one: students paying deposits
for rooms that turn out not to exist, or not to look anything like the
photographs.

Built by **Novithan Naidoo**. Runs locally on XAMPP.

---

## Status

Early. The foundation is in place and the data model is complete; most of
the application on top of it is not yet built.

| Area | State |
|---|---|
| Database schema | Complete — 9 tables |
| Accounts and sessions | Working — registers and logs in; no email verification or password reset |
| Interface | Rebuilt — tokenised stylesheet, listing cards, filters, deposit explainer |
| Property listings | Working — browse, filter by budget/NSFAS/instant, view detail |
| Booking flow | Skeleton — a booking can be created |
| Deposit protection | Simulated — statuses move, no real gateway yet |
| Payments (Paystack) | Not started |
| Support tickets | Schema only |
| Landlord area | Stub |
| Admin area | Stub |
| Automated tests | Not started |

---

## Running it

**Requirements:** XAMPP with Apache and MySQL running. PHP 8.1 or newer.

```
1. Put this folder at C:\xampp\htdocs\BeyondTheStay

2. Create your config file:
   copy app\config\config.example.php app\config\config.php

3. Create and populate the database:
   C:\xampp\php\php.exe database\install.php

4. Open http://localhost/BeyondTheStay/public
```

### Demo accounts

These are created by the installer. They are local test accounts with
published passwords and exist only on your machine.

| Role | Email | Password |
|---|---|---|
| Student | student@beyondthestay.test | `Student@55` |
| Landlord | landlord@beyondthestay.test | `Landlord@55` |
| Admin | admin@beyondthestay.test | `Admin@55Secure` |

### Real photographs (optional)

Listings ship with generated SVG placeholders. To replace them with real
photographs, get a free key from [Pexels](https://www.pexels.com/api/),
put it in `config.php` under `images.api_key`, then:

```
C:\xampp\php\php.exe database\fetch_images.php
```

Images are downloaded once and cached on disk, so the running application
never calls the API and works offline. They are gitignored — regenerate
them rather than committing them.

---

## How it is laid out

```
app/
  config/      config.php (gitignored) and its committed template
  includes/    bootstrap, header, footer — bootstrap.php holds the helpers
database/
  schema.sql       every table
  seed.sql         sample properties
  install.php      creates the database and runs both of the above
  fetch_images.php downloads and caches accommodation photographs
public/          the web root — every page the browser reaches
  assets/        css, js, images
  uploads/       user documents, gitignored, PHP execution blocked
tests/           empty for now
docs/            design notes
```

`public/` is the only folder a browser should ever reach. Everything above
it — config, credentials, includes — sits outside it deliberately.

---

## The data model

Nine tables. The ones worth understanding:

**`bookings`** carries a status through
`pending → approved → deposit_held → checked_in → completed`, with
`rejected` and `cancelled` as exits. A landlord has a `response_deadline`
to accept or decline, so a request cannot sit unanswered forever.

**`deposits`** holds the deposit's state separately:
`not_paid → held → released`, or `refunded`. One row per booking, enforced
by a unique key — a booking can never end up with two deposits against it.

**`support_tickets`** and **`ticket_messages`** are separate on purpose.
The status lives on the ticket, not on the last message, because "who is
this waiting on" is a property of the issue. `ticket_messages.is_internal`
marks staff-only notes; the student's view must filter on it, and there is
a test for exactly that.

**`property_media`** records where each photograph came from
(`source`, `attribution`, `source_url`). Stock photography licences ask for
credit, and a column is the only way to still have that information when
the listing renders.

**`audit_logs`** records who did what. Money moves in this application;
being able to answer "who released that deposit, and when" is not
optional.

---

## Security notes

Already in place, in `app/includes/bootstrap.php`:

- Prepared statements throughout, with `PDO::ATTR_EMULATE_PREPARES` off
- `password_hash` / `password_verify`, never a hand-rolled hash
- CSRF tokens on every form that writes
- Session cookies set `httponly` and `samesite`
- A content security policy, `X-Frame-Options: DENY`, `nosniff`
- `public/uploads/` refuses to execute PHP, via `.htaccess`

Not yet, and known:

- **Login throttling is bypassable.** `enforce_login_throttle()` counts
  failed attempts in `$_SESSION`. An attacker who simply does not send a
  session cookie gets a fresh session, and a fresh count of zero, on every
  request. It stops a confused user, not an attack. It needs to key on IP
  address and email in a database table.
- No email verification and no password reset
- Authorisation is thin outside `require_auth()` — most pages check the
  role but not the ownership of the record being acted on
- Deposit handling is simulated; no gateway and no webhook signature verification
- `walk_minutes()` is a stub that returns null, deliberately, rather than
  inventing a distance to campus

The database credentials in `config.example.php` are XAMPP's defaults
(`root`, no password). That is acceptable on a local machine that nothing
else can reach, and acceptable nowhere else.

---

## Origins

The data model — users, properties, bookings, deposits, documents, audit
logs — began as the schema for a university group project (EMERGEX,
Richfield, 2026) which I worked on with three other students. The booking
state machine and the deposit-holding design came out of that work and are not
solely mine.

Everything built on top of it here is new, and the direction is my own.
