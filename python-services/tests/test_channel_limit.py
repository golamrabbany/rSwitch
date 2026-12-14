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


# --- trunk limit: trunks.max_channels, outgoing calls per trunk ---------------

from types import SimpleNamespace


class TrunkConn(Conn):
    """`limit` answers the next position from `usages`; `limit_usage` api answers `room`."""

    def __init__(self, usages=(), room=None):
        super().__init__(usage=None)
        self.usages = list(usages)
        self.room = room or {}

    async def exec(self, app, *args):
        self.calls.append((app, ",".join(args)))
        if app == "limit":
            self.channel_vars["variable_limit_usage"] = str(self.usages.pop(0))
        return ""

    async def api(self, cmd):
        self.calls.append(("api", cmd))
        if cmd.startswith("limit_usage "):
            return str(self.room.get(int(cmd.split()[-1]), "-ERR"))
        return "+OK"


def route(tid, max_channels=600):
    return SimpleNamespace(tid=tid, trunk_max_channels=max_channels)


def test_pick_trunk_first_with_room():
    c = TrunkConn(usages=[3])
    primary = route(4)
    assert run(channel_limit.pick_trunk(c, [primary, route(7)], "enforce")) is primary
    assert c.calls == [("limit", "hash rswitch_trunk 4 -1")]


def test_pick_trunk_full_primary_falls_to_next_and_releases():
    c = TrunkConn(usages=[601, 1])
    second = route(7)
    assert run(channel_limit.pick_trunk(c, [route(4), second], "enforce")) is second
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_trunk 4") in c.calls
    assert ("limit", "hash rswitch_trunk 7 -1") in c.calls


def test_pick_trunk_none_with_room_returns_none():
    c = TrunkConn(usages=[601, 51])
    assert run(channel_limit.pick_trunk(c, [route(4), route(7, 50)], "enforce")) is None
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_trunk 7") in c.calls


def test_pick_trunk_log_mode_keeps_primary(caplog):
    c = TrunkConn(usages=[700])
    primary = route(4)
    with caplog.at_level("WARNING"):
        assert run(channel_limit.pick_trunk(c, [primary], "log")) is primary
    assert "TRUNK_CHANNEL_LIMIT would reject trunk=trunk 4 usage=700 max=600" in caplog.text


def test_pick_trunk_same_tid_counted_once():
    c = TrunkConn(usages=[601])
    assert run(channel_limit.pick_trunk(c, [route(4), route(4)], "enforce")) is None
    assert [x for x in c.calls if x[0] == "limit"] == [("limit", "hash rswitch_trunk 4 -1")]


def test_pick_trunk_off_does_not_count():
    c = TrunkConn()
    primary = route(4)
    assert run(channel_limit.pick_trunk(c, [primary], "off")) is primary
    assert c.calls == []


@pytest.mark.parametrize("usage,max_channels,expected", [
    (599, 600, True), (600, 600, False), ("-ERR", 600, True), (5, None, True), (5, 0, True),
])
def test_has_room(usage, max_channels, expected):
    c = TrunkConn(room={4: usage})
    assert run(channel_limit.has_room(c, 4, max_channels)) is expected


def test_move_slot_releases_then_counts():
    c = TrunkConn(usages=[1])
    run(channel_limit.move_slot(c, 4, 7))
    assert c.calls == [("api", "uuid_limit_release uuid-1 hash rswitch_trunk 4"),
                       ("limit", "hash rswitch_trunk 7 -1")]


def test_trunk_mode_is_its_own_setting():
    assert channel_limit.TRUNK_SETTING == "trunk_channel_limit_mode"
    assert channel_limit.TRUNK_REALM == "rswitch_trunk"


# --- the outbound handler's trunk step (apply_trunk_limit) ---------------------

class SlotConn(TrunkConn):
    def __init__(self, **kw):
        super().__init__(**kw)
        self.vars = {}

    async def set_variable(self, name, value):
        self.vars[name] = str(value)


def test_apply_full_primary_moves_to_failover_route():
    c = SlotConn(usages=[601, 1])
    primary, second = route(4), route(7)
    chosen, rest = run(channel_limit.apply_trunk_limit(c, primary, [second], "enforce", sip_id=10, user_id=55))
    assert chosen is second and rest == []
    assert c.vars["rswitch_trunk_slot"] == "7"


def test_apply_failover_only_with_room():
    c = SlotConn(usages=[1], room={7: 50, 9: 3})
    primary, full, ok = route(4), route(7, 50), route(9, 10)
    chosen, rest = run(channel_limit.apply_trunk_limit(c, primary, [full, ok], "enforce", sip_id=10, user_id=55))
    assert chosen is primary and rest == [ok]


def test_apply_all_full_releases_sip_and_account_slots():
    c = SlotConn(usages=[601])
    assert run(channel_limit.apply_trunk_limit(c, route(4), [], "enforce", sip_id=10, user_id=55)) is None
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_sip 10") in c.calls
    assert ("api", "uuid_limit_release uuid-1 hash rswitch_acct 55") in c.calls
    assert "rswitch_trunk_slot" not in c.vars


def test_apply_log_mode_keeps_routes_and_counts():
    c = SlotConn(usages=[700])
    primary, second = route(4), route(7)
    chosen, rest = run(channel_limit.apply_trunk_limit(c, primary, [second], "log", sip_id=10, user_id=55))
    assert chosen is primary and rest == [second]
    assert c.vars["rswitch_trunk_slot"] == "4"


def test_apply_off_changes_nothing():
    c = SlotConn()
    primary, second = route(4), route(7)
    assert run(channel_limit.apply_trunk_limit(c, primary, [second], "off", sip_id=10, user_id=55)) == (primary, [second])
    assert c.calls == [] and c.vars == {}


def test_trunk_channel_limit_reject_is_busy_too():
    from tests.test_flows import FakeConn

    class Handler:
        async def handle(self, conn, session):
            await conn.set_variable("ROUTE_ACTION", "REJECT")
            await conn.set_variable("ROUTE_REJECT_REASON", "TRUNK_CHANNEL_LIMIT")

    conn = FakeConn()
    orig = flows._outbound
    flows._outbound = Handler()
    try:
        run(flows.run_outbound(conn, None))
    finally:
        flows._outbound = orig
    assert ("hangup", "USER_BUSY") in conn.executed
    assert "answer" not in conn.apps()


# --- transit: trunk to trunk -----------------------------------------------------

class TransitSession:
    """Answers the mode query and the route query; records any INSERT."""

    def __init__(self, mode, routes):
        self.mode, self.routes, self.inserts = mode, routes, 0

    def execute(self, stmt, params=None):
        sql = str(stmt)
        s = self
        if "INSERT" in sql:
            self.inserts += 1

        class R:
            def scalar(self_inner):
                return s.mode

            def fetchall(self_inner):
                return s.routes
        return R()

    def commit(self):
        pass

    def rollback(self):
        pass


class TransitConn(SlotConn):
    async def verbose(self, msg, level=1):
        pass


def transit_route(tid, max_channels):
    return SimpleNamespace(tid=tid, trunk_max_channels=max_channels, prefix="880", priority=1, weight=1,
                           remove_prefix=None, add_prefix=None, tech_prefix=None, trunk_name="T",
                           cli_mode=None, cli_override_number=None, id=1, trunk_id=tid)


def test_transit_full_trunk_means_no_route():
    from call_control.transit_handler import TransitCallHandler
    session = TransitSession("enforce", [transit_route(4, 1)])
    c = TransitConn(usages=[2])
    assert run(TransitCallHandler()._process(c, session, 9, "8801711", "8801811")) is False
    assert session.inserts == 0
    assert ("limit", "hash rswitch_trunk 4 -1") in c.calls


def test_transit_trunk_with_room_routes_and_counts():
    from call_control.transit_handler import TransitCallHandler
    session = TransitSession("enforce", [transit_route(4, 600)])
    c = TransitConn(usages=[1])
    assert run(TransitCallHandler()._process(c, session, 9, "8801711", "8801811")) is True
    assert session.inserts == 1
    assert c.vars["rswitch_trunk_slot"] == "4"


# --- review fixes ----------------------------------------------------------------

def test_failed_count_never_reuses_an_earlier_count():
    # limit exec answered -ERR (no new limit_usage), while the channel still holds 601
    # from the full trunk just tried: that stale number must not refuse this trunk.
    c = Conn(usage=None)
    c.channel_vars["variable_limit_usage"] = "601"
    assert run(channel_limit.admit(c, 7, "trunk 7", 50, "enforce", realm=channel_limit.TRUNK_REALM,
                                   kind="trunk")) is True


def test_outbound_handler_uses_the_picked_trunk_after_reachability():
    # The trunk step must run after unreachable failovers are dropped and before the
    # dial string / CDR are built from `primary`, and must rebind primary/remaining.
    import inspect
    from call_control import outbound_handler
    src = inspect.getsource(outbound_handler)
    reach = src.index("remaining = [r for r in remaining if ami.is_trunk_available(_ep(r))]")
    step = src.index("channel_limit.apply_trunk_limit(")
    rebind = src.index("primary, remaining = picked")
    dial = src.index("trunk_endpoint = f\"trunk-{primary.trunk_direction}-{primary.tid}\"")
    assert reach < step < rebind < dial
