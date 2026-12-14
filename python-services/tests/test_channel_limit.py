"""Per-SIP channel limit: count in FreeSWITCH (limit hash), decide by mode."""

import asyncio

import pytest

from call_control import channel_limit, flows


class Conn:
    """Answers `limit` the way mod_hash does: this call's position in limit_usage."""

    def __init__(self, usage):
        self.usage = usage
        self.calls = []
        self.channel_vars = {}

    def get_unique_id(self):
        return "uuid-1"

    async def exec(self, app, *args):
        self.calls.append((app, ",".join(args)))
        if app == "limit" and self.usage is not None:
            self.channel_vars["variable_limit_usage"] = str(self.usage)
        return ""

    async def get_variable(self, name):
        return self.channel_vars.get(f"variable_{name}")

    async def api(self, cmd):
        self.calls.append(("api", cmd))
        return "+OK"


def run(coro):
    return asyncio.run(coro)


def test_off_does_not_count():
    c = Conn(usage=999)
    assert run(channel_limit.admit(c, 7, "0960", 2, "off")) is True
    assert c.calls == []


@pytest.mark.parametrize("mode", ["log", "enforce"])
def test_counts_with_count_only_limit(mode):
    c = Conn(usage=1)
    assert run(channel_limit.admit(c, 7, "0960", 2, mode)) is True
    assert c.calls == [("limit", "hash rswitch_sip 7 -1")]


def test_at_the_limit_is_allowed():
    assert run(channel_limit.admit(Conn(usage=300), 7, "0960", 300, "enforce")) is True


def test_over_the_limit_enforce_refuses_and_gives_the_slot_back():
    c = Conn(usage=301)
    assert run(channel_limit.admit(c, 7, "0960", 300, "enforce")) is False
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_sip 7") in c.calls


def test_over_the_limit_log_mode_lets_it_through(caplog):
    c = Conn(usage=3)
    with caplog.at_level("WARNING"):
        assert run(channel_limit.admit(c, 7, "0960", 2, "log")) is True
    assert "CHANNEL_LIMIT would reject sip=0960 usage=3 max=2" in caplog.text
    assert not any(a == "api" for a, _ in c.calls)


def test_no_count_from_freeswitch_fails_open():
    assert run(channel_limit.admit(Conn(usage=None), 7, "0960", 2, "enforce")) is True


@pytest.mark.parametrize("max_channels", [0, None, "x"])
def test_no_usable_max_means_no_limit(max_channels):
    assert run(channel_limit.admit(Conn(usage=50), 7, "0960", max_channels, "enforce")) is True


class Session:
    def __init__(self, value=None, raises=False):
        self.value, self.raises, self.queries, self.rolled_back = value, raises, 0, False

    def execute(self, *_a, **_k):
        self.queries += 1
        if self.raises:
            raise RuntimeError("1142 SELECT denied")
        s = self

        class R:
            def scalar(self_inner):
                return s.value
        return R()

    def rollback(self):
        self.rolled_back = True


@pytest.fixture(autouse=True)
def fresh_cache():
    for c in channel_limit._caches.values():
        c.update(mode=None, at=0.0)


def test_mode_read_and_cached_for_15s():
    s = Session("enforce")
    assert channel_limit.get_mode(s, now=100.0) == "enforce"
    s.value = "off"
    assert channel_limit.get_mode(s, now=110.0) == "enforce"
    assert channel_limit.get_mode(s, now=116.0) == "off"
    assert s.queries == 2


def test_unknown_or_missing_mode_is_off():
    assert channel_limit.get_mode(Session("bogus"), now=1.0) == "off"
    channel_limit._cache.update(mode=None, at=0.0)
    assert channel_limit.get_mode(Session(None), now=1.0) == "off"


def test_unreadable_setting_keeps_last_mode_and_rolls_back():
    assert channel_limit.get_mode(Session("log"), now=1.0) == "log"
    s = Session(raises=True)
    assert channel_limit.get_mode(s, now=100.0) == "log"
    assert s.rolled_back


def test_unreadable_setting_with_no_history_is_off():
    assert channel_limit.get_mode(Session(raises=True), now=1.0) == "off"


# --- flow: a CHANNEL_LIMIT reject is a plain busy, not answered --------------

def test_channel_limit_reject_is_busy_not_answered():
    from tests.test_flows import FakeConn

    class Handler:
        async def handle(self, conn, session):
            await conn.set_variable("ROUTE_ACTION", "REJECT")
            await conn.set_variable("ROUTE_REJECT_REASON", "CHANNEL_LIMIT")

    conn = FakeConn()
    orig = flows._outbound
    flows._outbound = Handler()
    try:
        run(flows.run_outbound(conn, None))
    finally:
        flows._outbound = orig
    assert ("hangup", "USER_BUSY") in conn.executed
    assert "answer" not in conn.apps()
    assert "playback" not in conn.apps()


# --- account limit: all SIP accounts of one client together (users.max_channels) ----

def test_account_limit_counts_in_its_own_realm():
    c = Conn(usage=4)
    assert run(channel_limit.admit(c, 55, "client 55", 10, "enforce", realm=channel_limit.ACCOUNT_REALM,
                                   kind="account")) is True
    assert c.calls == [("limit", "hash rswitch_acct 55 -1")]


def test_account_limit_enforce_refuses_and_releases(caplog):
    c = Conn(usage=11)
    with caplog.at_level("WARNING"):
        assert run(channel_limit.admit(c, 55, "55", 10, "enforce", realm=channel_limit.ACCOUNT_REALM,
                                       kind="account")) is False
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_acct 55") in c.calls
    assert "ACCOUNT_CHANNEL_LIMIT reject account=55 usage=11 max=10" in caplog.text


def test_account_limit_log_mode_message(caplog):
    with caplog.at_level("WARNING"):
        assert run(channel_limit.admit(Conn(usage=11), 55, "55", 10, "log", realm=channel_limit.ACCOUNT_REALM,
                                       kind="account")) is True
    assert "ACCOUNT_CHANNEL_LIMIT would reject account=55 usage=11 max=10" in caplog.text


def test_sip_message_unchanged(caplog):
    with caplog.at_level("WARNING"):
        run(channel_limit.admit(Conn(usage=3), 7, "0960", 2, "log"))
    assert "CHANNEL_LIMIT would reject sip=0960 usage=3 max=2" in caplog.text
    assert "ACCOUNT_CHANNEL_LIMIT" not in caplog.text


def test_release_gives_a_slot_back():
    c = Conn(usage=1)
    run(channel_limit.release(c, channel_limit.REALM, 7))
    assert c.calls == [("api", "uuid_limit_release uuid-1 hash rswitch_sip 7")]


def test_the_two_modes_are_read_and_cached_separately():
    class KeyedSession(Session):
        def __init__(self, values):
            super().__init__()
            self.values, self.keys = values, []

        def execute(self, stmt, params=None, *_a, **_k):
            key = (params or {}).get("key")
            self.keys.append(key)
            v = self.values.get(key)

            class R:
                def scalar(self_inner):
                    return v
            return R()

    s = KeyedSession({"sip_channel_limit_mode": "enforce", "account_channel_limit_mode": "log"})
    assert channel_limit.get_mode(s, now=1.0) == "enforce"
    assert channel_limit.get_mode(s, now=1.0, key=channel_limit.ACCOUNT_SETTING) == "log"
    assert channel_limit.get_mode(s, now=2.0) == "enforce"
    assert s.keys == ["sip_channel_limit_mode", "account_channel_limit_mode"]


def test_account_channel_limit_reject_is_busy_too():
    from tests.test_flows import FakeConn

    class Handler:
        async def handle(self, conn, session):
            await conn.set_variable("ROUTE_ACTION", "REJECT")
            await conn.set_variable("ROUTE_REJECT_REASON", "ACCOUNT_CHANNEL_LIMIT")

    conn = FakeConn()
    orig = flows._outbound
    flows._outbound = Handler()
    try:
        run(flows.run_outbound(conn, None))
    finally:
        flows._outbound = orig
    assert ("hangup", "USER_BUSY") in conn.executed
    assert "answer" not in conn.apps()
