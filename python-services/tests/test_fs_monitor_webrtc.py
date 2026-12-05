import json

import pytest

from monitoring import fs_monitor
from monitoring import webrtc_listen
from monitoring.fs_monitor import FsMonitor

CH = "sofia/webrtc/wl-0123456789abcdef@123.136.31.91"


def ev(name, uid="L1", channel=CH, **extra):
    e = {"Event-Name": name, "Unique-ID": uid, "Channel-Name": channel,
         "Caller-Direction": "inbound",
         "variable_listen_admin_id": "7",
         "variable_listen_target_uuid": "T-UUID",
         "variable_listen_linked_id": "LINK-1",
         "variable_listen_user": "wl-0123456789abcdef"}
    e.update(extra)
    return e


@pytest.fixture
def mon():
    return FsMonitor(trunk_lookup=lambda ip: None, trunk_name_lookup=lambda e: None,
                     client_lookup=lambda s: "", cli_lookup=lambda u, l: None)


@pytest.fixture
def audits(monkeypatch):
    calls = []
    monkeypatch.setattr(fs_monitor, "write_audit", lambda a, i, d: calls.append((a, i, d)))
    return calls


async def test_webrtc_channel_not_in_active_calls(mon, audits):
    before = mon.get_stats()
    await mon.handle_event(ev("CHANNEL_CREATE"))
    await mon.handle_event(ev("CHANNEL_ANSWER"))
    assert mon.get_stats() == before
    assert mon.get_active_calls_list() == []
    assert not mon._legs and not mon._rows


async def test_answer_writes_listen_start(mon, audits):
    await mon.handle_event(ev("CHANNEL_CREATE"))
    await mon.handle_event(ev("CHANNEL_ANSWER"))
    assert audits == [("call.listen.start", 7, {
        "wl_user": "wl-0123456789abcdef", "target_uuid": "T-UUID", "linked_id": "LINK-1"})]


async def test_hangup_writes_listen_stop_once_with_duration(mon, audits, monkeypatch):
    t = [1000.0]
    monkeypatch.setattr(fs_monitor.time, "time", lambda: t[0])
    await mon.handle_event(ev("CHANNEL_CREATE"))
    await mon.handle_event(ev("CHANNEL_ANSWER"))
    t[0] = 1042.4
    await mon.handle_event(ev("CHANNEL_HANGUP_COMPLETE"))
    await mon.handle_event(ev("CHANNEL_HANGUP_COMPLETE"))
    stops = [a for a in audits if a[0] == "call.listen.stop"]
    assert stops == [("call.listen.stop", 7, {
        "wl_user": "wl-0123456789abcdef", "target_uuid": "T-UUID",
        "linked_id": "LINK-1", "duration_seconds": 42})]


async def test_unanswered_listener_writes_no_start(mon, audits):
    await mon.handle_event(ev("CHANNEL_CREATE"))
    await mon.handle_event(ev("CHANNEL_HANGUP_COMPLETE"))
    assert audits == []


async def test_snapshot_skips_listener_channels(mon, audits):
    snap = json.dumps({"rows": [{"uuid": "L1", "name": CH, "direction": "inbound"}]})
    await mon.load_snapshot(snap)
    assert mon.get_active_calls_list() == []


def test_build_audit_params_shape():
    p = webrtc_listen.build_audit_params("call.listen.start", 7, {"a": 1})
    assert p == {"user_id": 7, "action": "call.listen.start", "auditable_type": "system",
                 "auditable_id": 0, "new_values": json.dumps({"a": 1}),
                 "ip_address": "0.0.0.0", "user_agent": "rswitch-engine"}
