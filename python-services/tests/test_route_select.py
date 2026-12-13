"""Route selection: longest prefix wins, then priority, then weight.

`_weighted_select` used to pool every route sharing the best PRIORITY, whatever
its prefix length. A generic `880` route on another trunk then took a share of
calls that a more specific `88017` route should have carried, breaking the
longest-prefix rule the routes are sorted by.
"""

from types import SimpleNamespace

import pytest

from call_control.outbound_handler import _weighted_select


def route(prefix, priority, weight, tid):
    return SimpleNamespace(prefix=prefix, priority=priority, weight=weight, tid=tid)


def sorted_routes(*routes):
    # The SQL orders by LENGTH(prefix) DESC, priority ASC, weight DESC.
    return sorted(routes, key=lambda r: (-len(r.prefix), r.priority, -(r.weight or 0)))


@pytest.fixture
def pool(monkeypatch):
    """Capture the candidate pool random.choices is given; pick its LAST member."""
    seen = {}

    def choices(candidates, weights, k):
        seen["candidates"] = list(candidates)
        seen["weights"] = list(weights)
        return [candidates[-1]]

    import random  # _weighted_select imports random inside the function
    monkeypatch.setattr(random, "choices", choices)
    return seen


def test_shorter_prefix_with_same_priority_is_never_chosen(pool):
    specific = route("88017", 1, 1, tid=4)
    generic = route("880", 1, 100, tid=7)
    assert _weighted_select(sorted_routes(specific, generic)) is specific


def test_weight_still_splits_routes_of_the_same_prefix_and_priority(pool):
    a = route("88017", 1, 70, tid=4)
    b = route("88017", 1, 30, tid=7)
    generic = route("880", 1, 100, tid=9)
    _weighted_select(sorted_routes(a, b, generic))
    assert [r.tid for r in pool["candidates"]] == [4, 7]
    assert pool["weights"] == [70, 30]


def test_worse_priority_on_the_same_prefix_is_not_pooled(pool):
    best = route("88017", 1, 1, tid=4)
    backup = route("88017", 2, 100, tid=7)
    assert _weighted_select(sorted_routes(best, backup)) is best


# --- time windows --------------------------------------------------------------
# The engine selected time_start/time_end/days_of_week but never applied them: an
# office-hours route carried calls 24/7. Days apply on their own too (the admin
# form has a separate day restriction), times are [start, end), and a window
# whose end is before its start runs overnight. Times are the route's timezone.

from datetime import datetime, timedelta, timezone as tz

from call_control.outbound_handler import active_routes, route_active_at


def windowed(start=None, end=None, days=None, zone="UTC", tid=4):
    return SimpleNamespace(prefix="880", priority=1, weight=1, tid=tid,
                           time_start=start, time_end=end, days_of_week=days, timezone=zone)


def utc(y, mo, d, h, mi=0):
    return datetime(y, mo, d, h, mi, tzinfo=tz.utc)


# 2026-12-07 is a Monday; 2026-12-05 a Saturday.
MON_10_UTC = utc(2026, 12, 7, 10)


def test_route_without_window_is_always_active():
    assert route_active_at(windowed(), MON_10_UTC)


def test_inside_and_outside_a_daytime_window():
    r = windowed(timedelta(hours=9), timedelta(hours=17))   # MySQL TIME -> timedelta
    assert route_active_at(r, utc(2026, 12, 7, 9))
    assert route_active_at(r, utc(2026, 12, 7, 16, 59))
    assert not route_active_at(r, utc(2026, 12, 7, 17))     # end is exclusive
    assert not route_active_at(r, utc(2026, 12, 7, 8, 59))


def test_overnight_window():
    r = windowed("22:00:00", "06:00:00")
    assert route_active_at(r, utc(2026, 12, 7, 23))
    assert route_active_at(r, utc(2026, 12, 7, 5, 59))
    assert not route_active_at(r, utc(2026, 12, 7, 12))


def test_window_is_in_the_route_timezone():
    # 09:00-17:00 Dhaka (UTC+6) = 03:00-11:00 UTC.
    r = windowed("09:00:00", "17:00:00", zone="Asia/Dhaka")
    assert route_active_at(r, utc(2026, 12, 7, 3))
    assert not route_active_at(r, utc(2026, 12, 7, 12))


def test_days_apply_without_times():
    r = windowed(days="mon,tue,wed,thu,fri")
    assert route_active_at(r, MON_10_UTC)
    assert not route_active_at(r, utc(2026, 12, 5, 10))      # Saturday


def test_day_is_taken_in_the_route_timezone():
    # Sunday 20:00 UTC is already Monday 02:00 in Dhaka.
    r = windowed(days="mon", zone="Asia/Dhaka")
    assert route_active_at(r, utc(2026, 12, 6, 20))


def test_unknown_timezone_falls_back_to_utc():
    r = windowed("09:00:00", "17:00:00", zone="Mars/Olympus")
    assert route_active_at(r, utc(2026, 12, 7, 10))


def test_active_routes_drops_inactive_and_keeps_order():
    night = windowed("22:00:00", "06:00:00", tid=7)
    always = windowed(tid=4)
    weekend = windowed(days="sat,sun", tid=9)
    assert [r.tid for r in active_routes([night, always, weekend], MON_10_UTC)] == [4]
