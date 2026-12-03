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
