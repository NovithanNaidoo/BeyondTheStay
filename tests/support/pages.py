"""
Page objects.
=============

Every selector lives here and nowhere else. When the markup changes, one
file changes — rather than hunting the same CSS string through a dozen
test files, which is how a suite stops being maintained and then stops
being run.

Each class exposes intent ("sign in as this person"), not mechanics
("fill #email, fill #password, click the button"). A test that reads
like the thing being tested survives a redesign.
"""

from __future__ import annotations

from playwright.sync_api import Page, expect

from . import config


class BasePage:
    def __init__(self, page: Page) -> None:
        self.page = page

    def open(self, path: str = "") -> None:
        self.page.goto(config.url(path), wait_until=config.WAIT_UNTIL)

    @property
    def flash_text(self) -> str:
        """Whatever the page is telling the user, as one string."""
        messages = self.page.locator(".flash")
        if messages.count() == 0:
            return ""
        return " ".join(messages.all_inner_texts())

    @property
    def is_signed_in(self) -> bool:
        return self.page.locator('a[href*="logout.php"]').count() > 0


class LoginPage(BasePage):
    def open(self, path: str = "login.php") -> None:
        super().open(path)

    def sign_in(self, email: str, password: str) -> None:
        self.page.fill("#email", email)
        self.page.fill("#password", password)
        self.page.click('button[type="submit"]')
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    def sign_in_as(self, account: dict) -> None:
        self.sign_in(account["email"], account["password"])


class RegisterPage(BasePage):
    def open(self, path: str = "register.php") -> None:
        super().open(path)

    def register(
        self,
        *,
        first: str,
        last: str,
        email: str,
        phone: str,
        password: str,
        student_number: str | None = None,
        role: str = "student",
        accept_terms: bool = True,
    ) -> None:
        self.page.check(f'input[name="role"][value="{role}"]')
        self.page.fill("#first_name", first)
        self.page.fill("#last_name", last)
        self.page.fill("#email", email)
        self.page.fill("#phone", phone)

        if student_number is not None:
            self.page.fill("#student_number", student_number)

        self.page.fill("#password", password)

        if accept_terms:
            self.page.check('input[name="terms"]')

        self.page.click('button[type="submit"]')
        self.page.wait_for_load_state(config.WAIT_UNTIL)


class PropertiesPage(BasePage):
    def open(self, path: str = "properties.php") -> None:
        super().open(path)

    def search(self, term: str) -> None:
        self.page.fill("#q", term)
        self.page.click('button[type="submit"]')
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    @property
    def card_count(self) -> int:
        return self.page.locator(".listing-card").count()

    @property
    def result_count_text(self) -> str:
        return self.page.locator(".results-count").inner_text()

    def open_first(self) -> None:
        self.page.locator(".listing-card__name a").first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    def titles(self) -> list[str]:
        return self.page.locator(".listing-card__name").all_inner_texts()

    def prices(self) -> list[int]:
        """Rent per card, as whole rand.

        The page renders "R 6 100" with a non-breaking space; stripping
        everything that is not a digit is more robust than matching the
        exact spacing, which has already changed once.
        """
        out = []
        for text in self.page.locator(".listing-card__price b").all_inner_texts():
            digits = "".join(c for c in text if c.isdigit())
            if digits:
                out.append(int(digits))
        return out


class PropertyPage(BasePage):
    def open_by_id(self, property_id: int) -> None:
        super().open(f"property.php?id={property_id}")

    @property
    def title(self) -> str:
        return self.page.locator("h1").first.inner_text()

    @property
    def has_book_button(self) -> bool:
        return self.page.locator('a[href*="book.php"]').count() > 0

    def start_booking(self) -> None:
        self.page.locator('a[href*="book.php"]').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    @property
    def shows_street_address(self) -> bool:
        """The exact street address must stay hidden until a booking is
        accepted. Checked by looking for the note that says so."""
        return "full street address is shared" not in self.page.content()


class BookingPage(BasePage):
    def submit(self, move_in: str, message: str = "") -> None:
        self.page.fill('input[name="move_in_date"]', move_in)
        if message:
            self.page.fill('textarea[name="message"]', message)
        self.page.click('button[type="submit"]')
        self.page.wait_for_load_state(config.WAIT_UNTIL)


class DashboardPage(BasePage):
    def open(self, path: str = "dashboard.php") -> None:
        super().open(path)

    @property
    def booking_count(self) -> int:
        return self.page.locator(".booking-card").count()

    def statuses(self) -> list[str]:
        return [t.strip() for t in self.page.locator(".booking-card .status").all_inner_texts()]

    @property
    def next_step_text(self) -> str:
        block = self.page.locator(".next-step")
        return block.inner_text() if block.count() else ""

    def pay_first_booking(self) -> None:
        """The simulated payment, used when no gateway is configured."""
        self.page.locator('button:has-text("Pay the deposit")').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    def confirm_checkin(self) -> None:
        self.page.once("dialog", lambda dialog: dialog.accept())
        self.page.locator('button:has-text("Confirm check-in")').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)


class LandlordPage(BasePage):
    def open(self, path: str = "landlord.php") -> None:
        super().open(path)

    def approve_first(self) -> None:
        self.page.locator('form:has(input[value="approve"]) button').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    def decline_first(self) -> None:
        self.page.locator('form:has(input[value="reject"]) button').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)


class AdminBookingsPage(BasePage):
    def open(self, path: str = "admin-bookings.php") -> None:
        super().open(path)

    @property
    def card_count(self) -> int:
        return self.page.locator(".booking-card").count()

    def set_status(self, booking_id: int, status: str) -> None:
        card = self.page.locator(f'.booking-card:has(input[value="{booking_id}"])')
        card.locator("select").select_option(status)
        card.locator('button[type="submit"]').first.click()
        self.page.wait_for_load_state(config.WAIT_UNTIL)

    def search(self, term: str) -> None:
        self.page.fill("#q", term)
        self.page.click('button:has-text("Filter")')
        self.page.wait_for_load_state(config.WAIT_UNTIL)
