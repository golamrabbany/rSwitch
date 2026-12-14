"""Call flows: the branching that lived in extensions.conf, now run by the engine.

[from-internal] -> run_outbound, [from-trunk] -> run_inbound, [hangup-handler]
-> finish. A FakeConn records every FreeSWITCH application the flow executes
and answers each bridge with a scripted originate_disposition.
"""

import asyncio

import pytest

from call_control import flows


class FakeConn:
    def __init__(self, bridge_results=(), channel_vars=None, hangup_vars=None, bridge_seconds=0.0):
        self.executed: list[tuple[str, str]] = []
        self.local_vars: dict[str, str] = {}
        self.channel_vars = {"Unique-ID": "a-1", "Caller-Destination-Number": "880171",
                             "Caller-Caller-ID-Number": "1001",
                             "variable_sip_network_ip": "10.246.31.4", **(channel_vars or {})}
        self.route_action = None
        self._bridges = list(bridge_results)
        self._hangup_vars = hangup_vars or {}
        self._bridge_seconds = bridge_seconds

    # CallConnection surface the flows use
    def get_unique_id(self):
        return "a-1"

    async def get_variable(self, name):
        from call_control.fs_vars import translate
        return translate(name, self.channel_vars, self.local_vars)

    async def set_variable(self, name, value):
        if name == "ROUTE_ACTION":
            self.route_action = value
        self.local_vars[name] = str(value)

    async def execute(self, app, arg=""):
        self.executed.append((app, arg))
        if app == "bridge":
            result = self._bridges.pop(0) if self._bridges else "SUCCESS"
            if not isinstance(result, dict):  # a disposition; SUCCESS = answered
                result = {"variable_originate_disposition": result,
                          "Caller-Channel-Answered-Time":
                              "1794128370318888" if result == "SUCCESS" else "0"}
            # Variables stick to the channel; the other headers are only on the
            # CHANNEL_EXECUTE_COMPLETE event bridge returns (as in esl_protocol).
            self.channel_vars.update({k: v for k, v in result.items() if k.startswith("variable_")})
            if self._bridge_seconds:
                await asyncio.sleep(self._bridge_seconds)
            return {"Event-Name": "CHANNEL_EXECUTE_COMPLETE",
                    **{k: v for k, v in result.items() if not k.startswith("variable_")}}
        return {"Event-Name": "CHANNEL_EXECUTE_COMPLETE"}

    async def api(self, command):
        self.executed.append(("api", command))
        return "+OK"

    async def exec(self, app, *args):
        # As esl_protocol.EslConnection.exec for a plain application.
        await self.execute(app.lower(), ",".join(args))
        return ""

    async def wait_for_hangup(self, timeout=14400):
        self.channel_vars.update(self._hangup_vars)
        return {"Event-Name": "CHANNEL_HANGUP_COMPLETE", **self._hangup_vars}

    def apps(self):
        return [a for a, _ in self.executed]

    def bridges(self):
        return [arg for a, arg in self.executed if a == "bridge"]


class Recorder:
    """Stands in for a handler: sets the given variables, records the call."""

    def __init__(self, sets=None, raises=None, delay=0.0):
        self.sets = sets or {}
        self.raises = raises
        self.delay = delay
        self.calls = 0
        self.seen = {}

    async def handle(self, conn, session):
        self.calls += 1
        self.seen = dict(conn.local_vars)
        if self.delay:
            await asyncio.sleep(self.delay)
        if self.raises:
            raise self.raises
        for k, v in self.sets.items():
            await conn.set_variable(k, v)


@pytest.fixture
def handlers(monkeypatch):
    h = {name: Recorder() for name in ("outbound", "inbound", "forward", "call_end")}
    monkeypatch.setattr(flows, "_outbound", h["outbound"])
    monkeypatch.setattr(flows, "_inbound", h["inbound"])
    monkeypatch.setattr(flows, "_forward", h["forward"])
    monkeypatch.setattr(flows, "_call_end", h["call_end"])
    monkeypatch.setattr(flows, "trunk_endpoint_for_ip", lambda session, ip: "trunk-both-4")
    return h


TRUNK = "sofia/gateway/trunk-both-4/880171"
FAILOVER = "sofia/gateway/trunk-both-7/880171"


def outbound_route(**extra):
    return {"ROUTE_ACTION": "DIAL", "ROUTE_DIAL_STRING": TRUNK, "ROUTE_DIAL_TIMEOUT": "60",
            "ROUTE_CLI_NUM": "8809610", "ROUTE_CLI_NAME": "Acme", "CDR_UUID": "u1", **extra}


# --- outbound ([from-internal]) ----------------------------------------------

async def test_reject_plays_noservice(handlers):
    handlers["outbound"].sets = {"ROUTE_ACTION": "REJECT"}
    conn = FakeConn()
    await flows.run_outbound(conn, None)
    assert conn.executed == [
        ("answer", ""), ("sleep", "500"),
        ("playback", "/usr/share/freeswitch/sounds/rswitch/ss-noservice.wav"), ("hangup", ""),
    ]


async def test_handler_exception_plays_error_and_hangs_up(handlers):
    handlers["outbound"].raises = RuntimeError("boom")
    conn = FakeConn()
    await flows.run_outbound(conn, None)
    assert conn.executed == [
        ("answer", ""),
        ("playback", "/usr/share/freeswitch/sounds/rswitch/an-error-has-occurred.wav"),
        ("hangup", ""),
    ]


async def test_outbound_bridge_carries_cdr_uuid_and_cli(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    [arg] = conn.bridges()
    assert "CDR_UUID=u1" in arg
    assert "rswitch_leg=trunk" in arg
    assert "origination_caller_id_number=8809610" in arg
    assert "origination_caller_id_name='Acme'" in arg
    assert "leg_timeout=60" in arg
    assert "jitterbuffer_msec=60:200" in arg
    assert arg.endswith("}" + TRUNK)


async def test_outbound_failover_on_busy(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_outbound(conn, None)
    bridges = conn.bridges()
    assert len(bridges) == 2
    assert bridges[1].endswith("}" + FAILOVER)
    assert "CDR_UUID=u1" in bridges[1]
    assert conn.local_vars["DIALSTATUS"] == "ANSWER"


class FakeSession:
    """Records the SQL the flow runs (statement text + parameters)."""

    def __init__(self):
        self.statements: list[tuple[str, dict]] = []
        self.commits = 0

    def execute(self, stmt, params=None):
        self.statements.append((str(stmt), dict(params or {})))

    def commit(self):
        self.commits += 1

    def trunk_updates(self):
        return [p for sql, p in self.statements if "outgoing_trunk_id" in sql and "UPDATE" in sql]


async def test_failover_moves_the_cdr_to_the_failover_trunk(handlers):
    # The CDR is written with the primary trunk before dialling. When the call goes
    # out through the failover trunk, its trunk cost must use the failover trunk.
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    session = FakeSession()
    await flows.run_outbound(FakeConn(["USER_BUSY", "SUCCESS"]), session)
    assert session.trunk_updates() == [{"tid": 7, "uuid": "u1"}]
    assert session.commits >= 1


async def test_cdr_trunk_unchanged_when_primary_answers(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    session = FakeSession()
    await flows.run_outbound(FakeConn(["SUCCESS"]), session)
    assert session.trunk_updates() == []


async def test_failover_moves_the_trunk_slot(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER, rswitch_trunk_slot="4")
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_outbound(conn, None)
    ex = conn.executed
    release = ex.index(("api", "uuid_limit_release a-1 hash rswitch_trunk 4"))
    count = ex.index(("limit", "hash rswitch_trunk 7 -1"))
    bridges = [i for i, (app, _) in enumerate(ex) if app == "bridge"]
    assert bridges[0] < release < count < bridges[1]


async def test_failover_without_trunk_slot_moves_nothing(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_outbound(conn, None)
    assert not any("rswitch_trunk" in arg for _, arg in conn.executed)


async def test_outbound_no_failover_when_answered(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert len(conn.bridges()) == 1


async def test_outbound_no_failover_when_caller_cancelled(handlers):
    # Asterisk: GotoIf(DIALSTATUS = ANSWER) only; CANCEL went on to failover too,
    # but a cancelled caller has no channel left to dial from. FreeSWITCH would
    # refuse; the flow must not try.
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn(["ORIGINATOR_CANCEL"])
    await flows.run_outbound(conn, None)
    assert len(conn.bridges()) == 1
    assert conn.local_vars["DIALSTATUS"] == "CANCEL"


async def test_internal_call_has_no_trunk_leg_tag(handlers):
    handlers["outbound"].sets = {"ROUTE_ACTION": "DIAL_INTERNAL", "CDR_UUID": "u1",
                                 "ROUTE_DIAL_STRING": "user/1002@rswitch.local",
                                 "ROUTE_DIAL_TIMEOUT": "60", "ROUTE_CLI_NUM": "1001"}
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    [arg] = conn.bridges()
    assert "rswitch_leg" not in arg
    assert "origination_caller_id_number=1001" in arg
    assert arg.endswith("}user/1002@rswitch.local")


async def test_record_call_starts_record_session(handlers):
    handlers["outbound"].sets = outbound_route(RECORD_CALL="1")
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    ex = conn.executed
    req = ex.index(("set", "RECORD_BRIDGE_REQ=true"))
    rec = ex.index(("record_session", "/var/spool/rswitch/recording/u1.wav"))
    assert req < rec < conn.apps().index("bridge")


async def test_unsafe_cli_name_cannot_break_out_of_the_variable_block(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_CLI_NAME="A'},sofia/gateway/x/1")
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    [arg] = conn.bridges()
    head, _, target = arg.rpartition("}")
    assert target == TRUNK
    assert "sofia/gateway/x" not in target


async def test_dialedtime_excludes_routing_time(handlers):
    handlers["outbound"].sets = outbound_route()
    handlers["outbound"].delay = 0.3
    conn = FakeConn(["NO_ANSWER"], bridge_seconds=1.05)
    await flows.run_outbound(conn, None)
    assert conn.local_vars["DIALEDTIME"] == "1"


async def test_answeredtime_from_billmsec_only_when_answered(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"], hangup_vars={"variable_billmsec": "61999"})
    await flows.run_outbound(conn, None)
    assert handlers["call_end"].seen["ANSWEREDTIME"] == "61"

    conn = FakeConn(["NO_ANSWER"], hangup_vars={"variable_billmsec": "0"})
    await flows.run_outbound(conn, None)
    assert handlers["call_end"].seen["ANSWEREDTIME"] == ""


# --- finish ([hangup-handler]) -----------------------------------------------

async def test_finish_skips_call_end_without_cdr_uuid(handlers):
    handlers["outbound"].sets = {"ROUTE_ACTION": "REJECT"}
    await flows.run_outbound(FakeConn(), None)
    assert handlers["call_end"].calls == 0


async def test_finish_runs_call_end_with_cdr_uuid(handlers):
    handlers["outbound"].sets = outbound_route()
    await flows.run_outbound(FakeConn(["SUCCESS"]), None)
    assert handlers["call_end"].calls == 1
    assert handlers["call_end"].seen["DIALSTATUS"] == "ANSWER"


# --- inbound ([from-trunk]) ----------------------------------------------------

def inbound_route(**extra):
    return {"ROUTE_ACTION": "DIAL", "ROUTE_DIAL_STRING": "user/1001@rswitch.local",
            "ROUTE_DIAL_TIMEOUT": "30", "CDR_UUID": "in-1", **extra}


async def test_inbound_sets_trunk_endpoint_before_handler(handlers):
    handlers["inbound"].sets = inbound_route()
    await flows.run_inbound(FakeConn(["SUCCESS"]), None)
    assert handlers["inbound"].seen["TRUNK_ENDPOINT"] == "trunk-both-4"


async def test_inbound_puts_jitterbuffer_on_caller_leg(handlers):
    handlers["inbound"].sets = inbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    # The jitterbuffer APP needs a live RTP session, which the carrier leg does not
    # have before the bridge; the channel variable is applied when RTP starts.
    assert conn.executed.index(("set", "jitterbuffer_msec=60:200")) < conn.apps().index("bridge")
    assert "jitterbuffer" not in conn.apps()


async def test_inbound_cfnr_forwards_on_noanswer(handlers):
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfnr",
                                             FORWARD_DIAL_STRING="sofia/gateway/trunk-both-4/8801812")
    handlers["forward"].sets = {"FORWARD_CDR_UUID": "fwd-1"}
    conn = FakeConn(["NO_ANSWER", "SUCCESS"])
    await flows.run_inbound(conn, None)
    assert handlers["forward"].calls == 1
    bridges = conn.bridges()
    assert len(bridges) == 2
    assert bridges[1].endswith("}sofia/gateway/trunk-both-4/8801812")
    assert "leg_timeout=60" in bridges[1]
    assert handlers["call_end"].seen["CDR_UUID"] == "fwd-1"


async def test_inbound_cfb_does_not_forward_on_noanswer(handlers):
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfb",
                                             FORWARD_DIAL_STRING="sofia/gateway/trunk-both-4/8801812")
    conn = FakeConn(["NO_ANSWER"])
    await flows.run_inbound(conn, None)
    assert handlers["forward"].calls == 0
    assert len(conn.bridges()) == 1


async def test_inbound_cfnr_cfb_forwards_on_busy(handlers):
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfnr_cfb",
                                             FORWARD_DIAL_STRING="user/1002@rswitch.local")
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_inbound(conn, None)
    assert handlers["forward"].calls == 1


async def test_inbound_blocked_forward_does_not_dial(handlers):
    # ForwardCallHandler clears FORWARD_DIAL_STRING when the user cannot pay.
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfnr",
                                             FORWARD_DIAL_STRING="sofia/gateway/trunk-both-4/8801812")
    handlers["forward"].sets = {"FORWARD_CDR_UUID": "", "FORWARD_DIAL_STRING": ""}
    conn = FakeConn(["NO_ANSWER"])
    await flows.run_inbound(conn, None)
    assert len(conn.bridges()) == 1


async def test_inbound_reject(handlers):
    handlers["inbound"].sets = {"ROUTE_ACTION": "REJECT"}
    conn = FakeConn()
    await flows.run_inbound(conn, None)
    assert conn.apps() == ["answer", "sleep", "playback", "hangup"]


# --- prepaid call cap ---------------------------------------------------------
# outbound_handler sets CHANNEL(ABSOLUTE_TIMEOUT) to the seconds the balance
# covers. Under AGI that set Asterisk's channel timer; over ESL set_variable is
# local, so the flow must apply it or prepaid calls run past their balance.

async def test_absolute_timeout_becomes_sched_hangup_before_bridge(handlers):
    handlers["outbound"].sets = outbound_route(**{"CHANNEL(ABSOLUTE_TIMEOUT)": "1234"})
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert ("sched_hangup", "+1234 ALLOTTED_TIMEOUT") in conn.executed
    assert conn.apps().index("sched_hangup") < conn.apps().index("bridge")


async def test_absolute_timeout_applied_once_across_failover(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER,
                                               **{"CHANNEL(ABSOLUTE_TIMEOUT)": "600"})
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_outbound(conn, None)
    assert conn.apps().count("sched_hangup") == 1


async def test_absolute_timeout_applies_to_internal_and_inbound_too(handlers):
    handlers["outbound"].sets = {"ROUTE_ACTION": "DIAL_INTERNAL", "CDR_UUID": "u1",
                                 "ROUTE_DIAL_STRING": "user/1002@rswitch.local",
                                 "CHANNEL(ABSOLUTE_TIMEOUT)": "90"}
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert ("sched_hangup", "+90 ALLOTTED_TIMEOUT") in conn.executed

    handlers["inbound"].sets = inbound_route(**{"CHANNEL(ABSOLUTE_TIMEOUT)": "45"})
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    assert ("sched_hangup", "+45 ALLOTTED_TIMEOUT") in conn.executed


@pytest.mark.parametrize("bad", ["", "0", "-5", "abc", "12; hangup"])
async def test_unusable_absolute_timeout_falls_back_to_the_ceiling(handlers, bad):
    handlers["outbound"].sets = outbound_route(**{"CHANNEL(ABSOLUTE_TIMEOUT)": bad})
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert [e for e in conn.executed if e[0] == "sched_hangup"] == [("sched_hangup", "+7200 ALLOTTED_TIMEOUT")]


# --- maximum call duration (every call) ---------------------------------------
# Postpaid, inbound and transit calls had no cap: a dialler that stops sending
# audio but never hangs up kept a call open and billing for hours (RG, 8 Dec
# 2026: 113 min one-way). 7 days of RG data: 1 of 66,655 answered calls > 2 h.

async def test_postpaid_call_gets_the_two_hour_ceiling(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert ("sched_hangup", "+7200 ALLOTTED_TIMEOUT") in conn.executed
    assert conn.apps().index("sched_hangup") < conn.apps().index("bridge")


async def test_inbound_and_transit_calls_get_the_ceiling(handlers):
    handlers["inbound"].sets = inbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    assert ("sched_hangup", "+7200 ALLOTTED_TIMEOUT") in conn.executed


async def test_prepaid_cap_above_the_ceiling_is_cut_to_the_ceiling(handlers):
    handlers["outbound"].sets = outbound_route(**{"CHANNEL(ABSOLUTE_TIMEOUT)": "14400"})
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert [e for e in conn.executed if e[0] == "sched_hangup"] == [("sched_hangup", "+7200 ALLOTTED_TIMEOUT")]


async def test_ceiling_comes_from_settings_and_zero_turns_it_off(handlers, monkeypatch):
    monkeypatch.setattr(flows.get_settings(), "max_call_seconds", 3600)
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert ("sched_hangup", "+3600 ALLOTTED_TIMEOUT") in conn.executed

    monkeypatch.setattr(flows.get_settings(), "max_call_seconds", 0)
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert "sched_hangup" not in conn.apps()

    handlers["outbound"].sets = outbound_route(**{"CHANNEL(ABSOLUTE_TIMEOUT)": "300"})
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert ("sched_hangup", "+300 ALLOTTED_TIMEOUT") in conn.executed


# --- inbound caller-ID rewrite --------------------------------------------------
# inbound_handler reverses BD MNP on the caller number with
# set_variable("CALLERID(num|name)"). Under AGI that changed the channel's caller
# ID, so the phone (and any forward) showed the clean number.

async def test_inbound_callerid_rewrite_reaches_dialled_leg(handlers):
    handlers["inbound"].sets = inbound_route(**{"CALLERID(num)": "01711000000",
                                                "CALLERID(name)": "01711000000"})
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    [arg] = conn.bridges()
    assert "origination_caller_id_number=01711000000" in arg
    assert "origination_caller_id_name='01711000000'" in arg


async def test_inbound_callerid_rewrite_also_on_forward(handlers):
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfnr",
                                             FORWARD_DIAL_STRING="sofia/gateway/trunk-both-4/8801812",
                                             **{"CALLERID(num)": "01711000000"})
    conn = FakeConn(["NO_ANSWER", "SUCCESS"])
    await flows.run_inbound(conn, None)
    assert all("origination_caller_id_number=01711000000" in b for b in conn.bridges())


async def test_inbound_without_rewrite_leaves_caller_id_alone(handlers):
    handlers["inbound"].sets = inbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    assert "origination_caller_id" not in conn.bridges()[0]


@pytest.mark.parametrize("name", ["evil\\", "a\\',sofia/gateway/x/1", "x\\}y"])
async def test_backslash_in_caller_name_cannot_escape_the_quote(handlers, name):
    # A backslash escapes the next character in FreeSWITCH's {var} parser, so
    # "evil\" would turn the closing quote into a literal and break out.
    handlers["inbound"].sets = inbound_route(**{"CALLERID(num)": "01711", "CALLERID(name)": name})
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    [arg] = conn.bridges()
    block, _, target = arg.rpartition("}")
    assert "\\" not in block
    assert target == "user/1001@rswitch.local"


@pytest.mark.parametrize("num", ["0171,1", "01711\\", "01711'x", "+8801711000000"])
async def test_caller_number_is_safe_token_or_quoted_without_escapes(handlers, num):
    handlers["inbound"].sets = inbound_route(**{"CALLERID(num)": num})
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    [arg] = conn.bridges()
    block, _, target = arg.rpartition("}")
    assert "\\" not in block
    assert target == "user/1001@rswitch.local"


@pytest.mark.parametrize("name,kept", [
    ("A,B|C:_:D<E>", "ABC_DE"),
    ("Rahim (Office) +88", "Rahim (Office) +88"),
    ("রহিম", "রহিম"),
])
async def test_caller_name_is_allowlisted(handlers, name, kept):
    handlers["inbound"].sets = inbound_route(**{"CALLERID(num)": "01711", "CALLERID(name)": name})
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    assert f"origination_caller_id_name='{kept}'" in conn.bridges()[0]


# --- the caller hears why the call failed ------------------------------------
# Asterisk's final Hangup() reused the failed Dial's cause, so a busy callee gave
# the phone 486 Busy (busy tone). FreeSWITCH's bare `hangup` would clear normally.

@pytest.mark.parametrize("disposition", ["USER_BUSY", "NO_ANSWER", "CALL_REJECTED", "NORMAL_CIRCUIT_CONGESTION"])
async def test_failed_dial_cause_is_passed_to_hangup(handlers, disposition):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn([disposition])
    await flows.run_outbound(conn, None)
    assert conn.executed[-1] == ("hangup", disposition)


async def test_answered_call_hangs_up_plainly(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    assert conn.executed[-1] == ("hangup", "")


async def test_unsafe_disposition_is_not_passed_to_hangup(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["USER_BUSY extra"])
    await flows.run_outbound(conn, None)
    assert conn.executed[-1] == ("hangup", "")


# --- a failed bridge must not end the call -------------------------------------
# Asterisk's Dial() fell through to the next dialplan line; FreeSWITCH hangs the
# caller up after a failed bridge unless continue_on_fail is set -- which would
# kill failover and CFNR/CFB forwarding.

async def test_continue_on_fail_is_set_before_the_first_bridge(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn(["USER_BUSY", "SUCCESS"])
    await flows.run_outbound(conn, None)
    i = conn.executed.index(("set", "continue_on_fail=true"))
    assert i < conn.apps().index("bridge")
    assert conn.executed.count(("set", "continue_on_fail=true")) == 1


async def test_inbound_sets_continue_on_fail_too(handlers):
    handlers["inbound"].sets = inbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_inbound(conn, None)
    assert conn.executed.index(("set", "continue_on_fail=true")) < conn.apps().index("bridge")


# --- the CDR must be findable from FreeSWITCH alone -------------------------------
# If the engine restarts mid-call the call survives (FreeSWITCH keeps the bridge),
# but the CDR id lived only in engine memory. Put it on the caller's channel.

async def test_cdr_uuid_and_caller_tag_are_set_on_the_channel_before_the_bridge(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    b = conn.apps().index("bridge")
    assert conn.executed.index(("set", "CDR_UUID=u1")) < b
    assert conn.executed.index(("set", "rswitch_leg=caller")) < b


async def test_forward_cdr_is_republished_on_the_channel(handlers):
    handlers["inbound"].sets = inbound_route(FORWARD_ENABLED="1", FORWARD_TYPE="cfnr",
                                             FORWARD_DIAL_STRING="sofia/gateway/trunk-both-4/8801812")
    handlers["forward"].sets = {"FORWARD_CDR_UUID": "fwd-1"}
    conn = FakeConn(["NO_ANSWER", "SUCCESS"])
    await flows.run_inbound(conn, None)
    i = conn.executed.index(("set", "CDR_UUID=fwd-1"))
    assert i < len(conn.executed) - 1 and conn.executed.index(("set", "CDR_UUID=in-1")) < i


async def test_reject_publishes_nothing(handlers):
    handlers["outbound"].sets = {"ROUTE_ACTION": "REJECT"}
    conn = FakeConn()
    await flows.run_outbound(conn, None)
    assert not any(a == "set" and arg.startswith("CDR_UUID=") for a, arg in conn.executed)


# --- FreeSWITCH remembers each call's hangup details until the engine has them ----

async def test_publish_cdr_sets_reporting_hook(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn(["SUCCESS"])
    await flows.run_outbound(conn, None)
    [cmd] = [arg for app, arg in conn.executed if app == "api"]
    assert cmd.startswith("uuid_setvar a-1 api_reporting_hook hash insert/rswitch_cdr/u1/")
    assert cmd.endswith("/${originate_disposition}|${billmsec}|${duration}|${last_bridge_hangup_cause}|"
                        "${last_bridge_proto_specific_hangup_cause}|${hangup_cause}|"
                        "${rtp_audio_in_media_packet_count}|${rtp_audio_out_media_packet_count}|"
                        "${rtp_audio_in_skip_packet_count}|${rtp_audio_in_quality_percentage}|"
                        "${answer_epoch}")
    assert conn.apps().index("api") < conn.apps().index("bridge")


# --- broadcast ([from-broadcast]) ------------------------------------------------

class BroadcastDb:
    def execute(self, sql, params=None):
        from types import SimpleNamespace
        return SimpleNamespace(first=lambda: SimpleNamespace(
            voice_file="promo_42", survey_config='{"version": 2, "questions": []}'))


async def test_run_broadcast_loads_voice_and_survey_from_db(monkeypatch):
    seen = {}

    class H:
        async def handle(self, conn, session):
            seen.update(conn.local_vars)

    monkeypatch.setattr(flows, "_broadcast", H())
    conn = FakeConn(channel_vars={"variable_BROADCAST_ID": "9"})
    await flows.run_broadcast(conn, BroadcastDb())
    assert seen["VOICE_FILE"] == "promo_42"
    assert seen["SURVEY_CONFIG"] == '{"version": 2, "questions": []}'


async def test_run_broadcast_answers_waits_then_hands_to_handler(monkeypatch):
    order = []

    class H:
        async def handle(self, conn, session):
            order.append("handler")

    monkeypatch.setattr(flows, "_broadcast", H())
    conn = FakeConn(channel_vars={"variable_BROADCAST_ID": "9"})
    real_execute = conn.execute

    async def execute(app, arg=""):
        order.append(app)
        return await real_execute(app, arg)

    conn.execute = execute
    await flows.run_broadcast(conn, BroadcastDb())
    assert order == ["answer", "sleep", "handler", "hangup"]
    assert ("sleep", "500") in conn.executed


# --- early media, never answered (seen on RG 2026-12-04) ---------------------
# The carrier sends 183 + SDP, then fails without a 200 OK. FreeSWITCH reports
# originate_disposition=SUCCESS for that bridge, but the caller was never answered.

def early_media_then(cause):
    return {"variable_originate_disposition": "SUCCESS", "Caller-Channel-Answered-Time": "0",
            "Answer-State": "early", "variable_last_bridge_hangup_cause": cause}


@pytest.mark.parametrize("cause, status", [
    ("NORMAL_CLEARING", "NOANSWER"),    # Asterisk: cause 16 -> NO ANSWER
    ("NO_ANSWER", "NOANSWER"),
    ("USER_BUSY", "BUSY"),
    ("ORIGINATOR_CANCEL", "CANCEL"),    # caller hung up during the ringback
    ("NORMAL_UNSPECIFIED", "CHANUNAVAIL"),  # Asterisk: cause 31 -> FAILED
])
async def test_early_media_without_answer_is_not_answered(handlers, cause, status):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn([early_media_then(cause)], hangup_vars={"variable_billmsec": "0"})
    await flows.run_outbound(conn, None)
    assert conn.local_vars["DIALSTATUS"] == status
    assert handlers["call_end"].seen["ANSWEREDTIME"] == ""


async def test_early_media_failure_goes_to_failover(handlers):
    handlers["outbound"].sets = outbound_route(ROUTE_FAILOVER=FAILOVER)
    conn = FakeConn([early_media_then("NORMAL_CLEARING"), "SUCCESS"])
    await flows.run_outbound(conn, None)
    assert len(conn.bridges()) == 2


async def test_answered_bridge_is_still_answered(handlers):
    handlers["outbound"].sets = outbound_route()
    conn = FakeConn([{"variable_originate_disposition": "SUCCESS",
                      "Caller-Channel-Answered-Time": "1794128370318888",
                      "variable_last_bridge_hangup_cause": "NORMAL_CLEARING"}],
                    hangup_vars={"variable_billmsec": "7139"})
    await flows.run_outbound(conn, None)
    assert conn.local_vars["DIALSTATUS"] == "ANSWER"
    assert handlers["call_end"].seen["ANSWEREDTIME"] == "7"
