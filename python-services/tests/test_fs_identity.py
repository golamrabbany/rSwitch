"""Which trunk an inbound call came from, by source IP (was the PJSIP endpoint name)."""

from types import SimpleNamespace

from call_control.fs_identity import trunk_endpoint_for_ip


class StubSession:
    """Returns the given trunk rows for any query; records the bind params."""

    def __init__(self, rows):
        self.rows = rows
        self.params = None

    def execute(self, _sql, params=None):
        self.params = params
        return SimpleNamespace(fetchall=lambda: self.rows)


def row(id, direction, host, acl=None, status="active"):
    return SimpleNamespace(id=id, direction=direction, host=host, incoming_ip_acl=acl, status=status)


def test_matches_trunk_host():
    s = StubSession([row(4, "both", "10.246.31.4")])
    assert trunk_endpoint_for_ip(s, "10.246.31.4") == "trunk-both-4"


def test_matches_extra_incoming_ip():
    s = StubSession([row(7, "incoming", "9.9.9.9", "1.1.1.1, 2.2.2.2")])
    assert trunk_endpoint_for_ip(s, "2.2.2.2") == "trunk-incoming-7"


def test_no_match_is_none():
    s = StubSession([row(4, "both", "10.246.31.4")])
    assert trunk_endpoint_for_ip(s, "8.8.8.8") is None


def test_disabled_trunk_is_ignored():
    s = StubSession([row(4, "both", "10.246.31.4", status="disabled")])
    assert trunk_endpoint_for_ip(s, "10.246.31.4") is None


def test_lowest_id_wins_on_shared_ip():
    s = StubSession([row(9, "both", "10.0.0.1"), row(3, "incoming", "10.0.0.1")])
    assert trunk_endpoint_for_ip(s, "10.0.0.1") == "trunk-incoming-3"


def test_empty_ip_is_none():
    assert trunk_endpoint_for_ip(StubSession([row(4, "both", "10.246.31.4")]), "") is None


def test_matches_range_in_incoming_ip_acl():
    s = StubSession([row(7, "incoming", "9.9.9.9", "10.9.0.0/24")])
    assert trunk_endpoint_for_ip(s, "10.9.0.77") == "trunk-incoming-7"
    assert trunk_endpoint_for_ip(s, "10.9.1.77") is None
