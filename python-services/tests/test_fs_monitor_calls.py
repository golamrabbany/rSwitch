"""Active Calls from FreeSWITCH events (replaces the AMI listener's call tracking).

Fixtures are real events captured from FreeSWITCH 1.10.12 on 2026-11-08 (Plan 2
Task 1). The payload contract is frozen: the browser and Laravel read exactly
the message types and keys monitoring/ami_listener.py sends.
"""

import json
from pathlib import Path

import pytest

from call_control.esl_protocol import _parse_block
from monitoring.fs_monitor import FsMonitor

FIX = Path(__file__).parent / "fixtures" / "fs_events"

# Keys of each WebSocket message type, as monitoring/ami_listener.py sends them.
CALL_START_KEYS = {"type", "call", "stats"}
CALL_ANSWERED_KEYS = {"type", "call", "stats"}
CALL_END_KEYS = {"type", "unique_id", "linked_id", "caller", "callee", "duration", "stats"}
SNAPSHOT_KEYS = {"type", "calls", "stats"}
CALL_KEYS = {"unique_id", "linked_id", "channel", "caller", "callee", "call_flow", "state",
             "duration", "started_at", "answered_at", "trunk", "sip_account", "client"}
STATS_KEYS = {"total", "answered", "ringing", "inbound", "outbound"}


class FakeWs:
    def __init__(self):
        self.sent = []

    async def send_json(self, msg):
        self.sent.append(msg)

    def types(self):
        return [m["type"] for m in self.sent]


def events(group):
    return [_parse_block(p.read_text()) for p in sorted((FIX / group).glob("*.txt"))]


@pytest.fixture
def mon():
    m = FsMonitor(
        trunk_lookup=lambda ip: "trunk-both-45" if ip == "172.18.0.7" else None,
        trunk_name_lookup=lambda endpoint: {"trunk-both-45": "MMCL-001"}.get(endpoint),
        client_lookup=lambda sip: {"7770001": "E2E client"}.get(sip, ""),
        cli_lookup=lambda uid, linked: None,
    )
    ws = FakeWs()
    m.register_client(ws)
    return m, ws


async def replay(m, group, upto=None):
    for e in events(group)[:upto]:
        await m.handle_event(e)


async def test_outbound_call_is_one_row_with_phone_and_trunk(mon):
    m, _ = mon
    await replay(m, "outbound_answered", upto=5)   # creates, answers, bridge; not hung up
    calls = m.get_active_calls_list()
    assert len(calls) == 1
    c = calls[0]
    assert c["call_flow"] == "outbound"
    assert c["sip_account"] == "7770001"
    assert c["client"] == "E2E client"
    assert c["trunk"] == "MMCL-001"   # the trunk's name, not its gateway (trunk-both-45)
    assert c["state"] == "answered"
    assert c["caller"] == "7770001" and c["callee"] == "99912345"
    assert m.get_stats() == {"total": 1, "answered": 1, "ringing": 0, "inbound": 0, "outbound": 1}


async def test_broadcast_sequence_matches_ami_listener(mon):
    m, ws = mon
    await replay(m, "outbound_answered")
    assert ws.types() == ["call_start", "call_answered", "call_end"]
    start, answered, end = ws.sent
    assert set(start) == CALL_START_KEYS and set(start["call"]) == CALL_KEYS
    assert set(answered) == CALL_ANSWERED_KEYS and set(answered["call"]) == CALL_KEYS
    assert set(end) == CALL_END_KEYS
    assert set(start["stats"]) == STATS_KEYS
    # The row key never changes: call_end names the row call_start created.
    assert end["unique_id"] == start["call"]["unique_id"]
    assert m.get_active_calls_list() == []


async def test_dialled_trunk_leg_never_shows_as_inbound(mon):
    m, ws = mon
    b_leg = events("outbound_answered")[1]
    assert b_leg["Caller-Direction"] == "outbound"
    await m.handle_event(b_leg)
    assert ws.sent == []
    assert m.get_active_calls_list() == []


async def test_inbound_call_names_the_trunk_and_the_phone(mon):
    m, _ = mon
    await replay(m, "inbound", upto=5)
    [c] = m.get_active_calls_list()
    assert c["call_flow"] == "inbound"
    assert c["trunk"] == "MMCL-001"
    assert c["sip_account"] == "7770001"
    assert c["state"] == "answered"
    assert m.get_stats()["inbound"] == 1


async def test_busy_call_ends_without_answer(mon):
    m, ws = mon
    await replay(m, "outbound_busy")
    assert ws.types() == ["call_start", "call_end"]
    assert m.get_active_calls_list() == []


async def test_mark_call_rejected_removes_row(mon):
    m, ws = mon
    a_leg = events("outbound_answered")[0]
    await m.handle_event(a_leg)
    await m.mark_call_rejected(a_leg["Unique-ID"], "no_balance")
    assert m.get_active_calls_list() == []
    end = ws.sent[-1]
    assert end["type"] == "call_end" and end["reason"] == "no_balance" and end["duration"] == 0
    # Its later answer/hangup events are no-ops.
    for e in events("outbound_answered")[1:]:
        await m.handle_event(e)
    assert ws.types().count("call_end") == 1


async def test_snapshot_replaces_stale_calls(mon):
    m, ws = mon
    await replay(m, "inbound", upto=5)          # a call that will have ended while we were away
    await m.load_snapshot((FIX / "channels_midcall.json").read_text())
    calls = m.get_active_calls_list()
    assert len(calls) == 1
    assert calls[0]["unique_id"] == json.loads((FIX / "channels_midcall.json").read_text())["rows"][0]["uuid"]
    assert calls[0]["call_flow"] == "outbound" and calls[0]["sip_account"] == "7770001"
    assert ws.sent[-1]["type"] == "snapshot" and set(ws.sent[-1]) == SNAPSHOT_KEYS


async def test_snapshot_twice_does_not_duplicate(mon):
    m, _ = mon
    text = (FIX / "channels_midcall.json").read_text()
    await m.load_snapshot(text)
    await m.load_snapshot(text)
    assert len(m.get_active_calls_list()) == 1


async def test_empty_snapshot_clears_everything(mon):
    m, _ = mon
    await replay(m, "outbound_answered", upto=5)
    await m.load_snapshot("")
    assert m.get_active_calls_list() == []


async def test_get_call_legs_returns_caller_then_callee(mon):
    m, _ = mon
    await replay(m, "outbound_answered", upto=5)
    a_leg, b_leg = events("outbound_answered")[:2]
    caller, callee = m.get_call_legs(a_leg["Unique-ID"])
    assert caller.unique_id == a_leg["Unique-ID"]
    assert callee.unique_id == b_leg["Unique-ID"]
    assert m.get_call_legs("no-such-call") is None


async def test_random_cli_owner_is_shown(mon):
    m, ws = mon
    m._cli_lookup = lambda uid, linked: "09610000099"
    await replay(m, "outbound_answered", upto=1)
    call = ws.sent[0]["call"]
    assert call["sip_account"] == "09610000099" and call["caller"] == "09610000099"


async def test_dead_websocket_is_dropped(mon):
    m, _ = mon

    class Dead:
        async def send_json(self, msg):
            raise ConnectionError

    m.register_client(Dead())
    await replay(m, "outbound_busy")
    assert len(m._ws_clients) == 1


async def test_periodic_snapshot_survives_an_exception(monkeypatch):
    # The AMI listener caught errors in its 10 s self-correcting snapshot; one
    # exception must not stop it for the rest of the process.
    import monitoring.fs_monitor as fsm
    m = FsMonitor(trunk_lookup=lambda ip: None, client_lookup=lambda s: "", cli_lookup=lambda u, l: None)
    m._started = True
    m.register_client(FakeWs())
    monkeypatch.setattr(fsm, "_SNAPSHOT_SECONDS", 0)
    calls = {"n": 0}

    async def flaky():
        calls["n"] += 1
        if calls["n"] == 1:
            raise RuntimeError("boom")
        if calls["n"] >= 3:
            m._started = False

    m._broadcast_snapshot = flaky
    await m._periodic_snapshot()
    assert calls["n"] >= 3


def _early_bridge():
    """RG bridges on the carrier's 183 (early media): CHANNEL_BRIDGE arrives while
    the call is still ringing. Same event as the lab capture, minus the answer."""
    e = dict(events("outbound_answered")[4])
    assert e["Event-Name"] == "CHANNEL_BRIDGE"
    e["Answer-State"] = "early"
    e["Channel-Call-State"] = "EARLY"
    return e


async def test_bridge_during_early_media_is_still_ringing(mon):
    m, ws = mon
    a_leg, b_leg = events("outbound_answered")[:2]
    await m.handle_event(a_leg)
    await m.handle_event(b_leg)
    await m.handle_event(_early_bridge())
    [c] = m.get_active_calls_list()
    assert c["state"] == "ringing"
    assert c["answered_at"] is None and c["duration"] == 0
    assert "call_answered" not in ws.types()
    assert m.get_stats()["ringing"] == 1 and m.get_stats()["answered"] == 0


async def test_duration_starts_at_the_answer_not_the_ring(mon, monkeypatch):
    import monitoring.active_calls as ac
    import monitoring.fs_monitor as fm
    now = [1000.0]
    monkeypatch.setattr(ac.time, "time", lambda: now[0])
    monkeypatch.setattr(fm.time, "time", lambda: now[0])
    m, ws = mon
    a_leg, b_leg, b_answer = events("outbound_answered")[:3]
    await m.handle_event(a_leg)
    await m.handle_event(b_leg)
    await m.handle_event(_early_bridge())
    now[0] = 1020.0                       # 20 s of ringing
    await m.handle_event(b_answer)        # the carrier's 200 OK
    now[0] = 1025.0
    [c] = m.get_active_calls_list()
    assert c["state"] == "answered"
    assert c["answered_at"] == 1020.0
    assert c["duration"] == 5
    assert ws.types() == ["call_start", "call_answered"]


async def test_unknown_trunk_falls_back_to_the_gateway_name():
    m = FsMonitor(trunk_lookup=lambda ip: None, client_lookup=lambda s: "",
                  cli_lookup=lambda u, l: None, trunk_name_lookup=lambda endpoint: None)
    await replay(m, "outbound_answered", upto=5)
    [c] = m.get_active_calls_list()
    assert c["trunk"] == "trunk-both-45"


async def test_snapshot_names_the_outbound_trunk(mon):
    m, _ = mon
    await m.load_snapshot((FIX / "channels_midcall.json").read_text())
    [c] = m.get_active_calls_list()
    assert c["trunk"] == "MMCL-001"
