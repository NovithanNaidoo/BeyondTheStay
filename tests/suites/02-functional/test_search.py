"""
Search and filtering — black box.

Driven entirely through the interface, with no knowledge of the SQL
behind it. If the filter claims to show homes under R5 000, every card
on the page has to be under R5 000.
"""

import pytest

from support import config
from support.pages import PropertiesPage

pytestmark = pytest.mark.functional


def test_unfiltered_search_lists_properties(page):
    properties = PropertiesPage(page)
    properties.open()
    assert properties.card_count > 0, "no properties listed at all"


def test_count_matches_the_cards_shown(page):
    """The heading must not claim a number the page does not show."""
    properties = PropertiesPage(page)
    properties.open()

    stated = "".join(c for c in properties.result_count_text if c.isdigit())
    assert int(stated) == properties.card_count, \
        f"heading says {stated}, page shows {properties.card_count} cards"


@pytest.mark.parametrize("city", ["Cape Town", "Durban", "Pretoria"])
def test_search_by_city_returns_only_that_city(page, city):
    page.goto(config.url(f"properties.php?q={city.replace(' ', '+')}"),
              wait_until=config.WAIT_UNTIL)

    cards = page.locator(".listing-card__meta").all_inner_texts()
    assert cards, f"no results for {city}"

    wrong = [c for c in cards if city.lower() not in c.lower()]
    assert not wrong, f"results outside {city}: {wrong}"


def test_budget_filter_excludes_dearer_rooms(page):
    budget = 4000
    page.goto(config.url(f"properties.php?max_price={budget}"),
              wait_until=config.WAIT_UNTIL)

    properties = PropertiesPage(page)
    over = [p for p in properties.prices() if p > budget]
    assert not over, f"rooms above R{budget} shown: {over}"


def test_nsfas_filter_only_shows_accredited(page):
    page.goto(config.url("properties.php?nsfas=1"), wait_until=config.WAIT_UNTIL)

    cards = page.locator(".listing-card")
    assert cards.count() > 0, "no NSFAS results"

    for i in range(cards.count()):
        chips = cards.nth(i).locator(".chip").all_inner_texts()
        assert any("nsfas" in c.lower() for c in chips), \
            f"card {i} has no NSFAS chip but passed the filter"


def test_nsfas_any_does_not_filter(page):
    """Regression.

    The home page's Funding select submits nsfas="" for "Any". The
    filter originally used isset(), which is true for an empty string,
    so choosing "Any" silently showed only NSFAS homes.
    """
    page.goto(config.url("properties.php"), wait_until=config.WAIT_UNTIL)
    everything = PropertiesPage(page).card_count

    page.goto(config.url("properties.php?nsfas="), wait_until=config.WAIT_UNTIL)
    with_empty = PropertiesPage(page).card_count

    assert with_empty == everything, \
        f'nsfas="" filtered the results ({with_empty} of {everything})'


def test_no_matches_shows_an_empty_state_not_an_error(page):
    page.goto(config.url("properties.php?q=zzzznowhere"), wait_until=config.WAIT_UNTIL)

    assert page.locator(".empty-state").count() == 1
    assert PropertiesPage(page).card_count == 0


def test_search_term_survives_into_the_box(page):
    """A filtered page must show what it was filtered by."""
    page.goto(config.url("properties.php?q=Durban"), wait_until=config.WAIT_UNTIL)
    assert page.input_value("#q") == "Durban"
