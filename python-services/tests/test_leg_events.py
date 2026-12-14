"""Trunk-leg RTP stats arrive as the trunk leg's own CHANNEL_HANGUP_COMPLETE event
(an inbound ESL subscription), replacing Asterisk's [set-jb] -> [leg-qos] push."""

import pytest

from call_control import leg_events


class Recorder:
    def __init__(self):
        self.conns = []

    async def handle(self, conn, session):
        self.conns.append(conn)


@pytest.fixture
def leg_qos(monkeypatch):
    r = Recorder()
    monkeypatch.setattr(leg_events, "_leg_qos", r)
    return r


def trunk_event(**extra):
    return {"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_CDR_UUID": "u1",
            "variable_rswitch_leg": "trunk", "variable_answer_epoch": "1794121225",
            "variable_rtp_audio_in_media_packet_count": "251", **extra}


async def test_trunk_leg_event_updates_cdr(leg_qos):
    await leg_events.handle_leg_event(trunk_event(), lambda: None)
    assert len(leg_qos.conns) == 1
    assert await leg_qos.conns[0].get_variable("CDR_UUID") == "u1"


async def test_non_trunk_leg_ignored(leg_qos):
    await leg_events.handle_leg_event(trunk_event(variable_rswitch_leg=""), lambda: None)
    assert leg_qos.conns == []


@pytest.mark.parametrize("answer_epoch", ["0", ""])
async def test_unanswered_failover_leg_ignored(leg_qos, answer_epoch):
    # A failed primary leg carries the same CDR_UUID; its empty stats must not
    # overwrite the answering leg's.
    await leg_events.handle_leg_event(trunk_event(variable_answer_epoch=answer_epoch), lambda: None)
    assert leg_qos.conns == []


async def test_other_events_ignored(leg_qos):
    await leg_events.handle_leg_event(trunk_event(**{"Event-Name": "CHANNEL_ANSWER"}), lambda: None)
    assert leg_qos.conns == []


async def test_session_is_closed(leg_qos):
    closed = []

    class S:
        def close(self):
            closed.append(True)

    await leg_events.handle_leg_event(trunk_event(), S)
    assert closed == [True]


# --- caller legs: finalise a CDR the engine lost --------------------------------

class CallEndRecorder:
    def __init__(self):
        self.conns = []

    async def handle(self, conn, session):
        self.conns.append(conn)


def caller_event(**extra):
    return {"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_CDR_UUID": "a1",
            "variable_rswitch_leg": "caller", "variable_originate_disposition": "SUCCESS",
            "variable_billmsec": "20450", "variable_duration": "23", **extra}


@pytest.fixture
def call_end(monkeypatch):
    r = CallEndRecorder()
    monkeypatch.setattr(leg_events, "_call_end", r)
    monkeypatch.setattr(leg_events, "_FINALISE_GRACE", 0)
    return r


async def test_caller_leg_with_unfinalised_cdr_is_finalised(call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: uuid == "a1")
    await leg_events.finalise_if_lost(caller_event(), lambda: None)
    assert len(call_end.conns) == 1
    conn = call_end.conns[0]
    assert await conn.get_variable("DIALSTATUS") == "ANSWER"
    assert await conn.get_variable("ANSWEREDTIME") == "20"


async def test_caller_leg_already_finalised_by_the_flow_is_left_alone(call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: False)
    await leg_events.finalise_if_lost(caller_event(), lambda: None)
    assert call_end.conns == []


async def test_caller_leg_without_cdr_is_ignored(call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: True)
    await leg_events.finalise_if_lost(caller_event(variable_CDR_UUID=""), lambda: None)
    assert call_end.conns == []


async def test_caller_event_does_not_go_to_leg_qos(leg_qos, call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: False)
    await leg_events.handle_leg_event(caller_event(), lambda: None)
    assert leg_qos.conns == []


# --- sweep: CDRs whose caller hung up while the engine was down ------------------

from pathlib import Path

FIXTURE = (Path(__file__).parent / "fixtures" / "fs_hash_dump.txt").read_text()


def test_parse_hash_dump_fixture():
    parsed = leg_events.parse_hash_dump(FIXTURE)
    assert set(parsed) == {"0576a09b-7652-48d7-8f38-1d8667fc29ca", "11111111-2222-3333-4444-555555555555"}
    ev = parsed["0576a09b-7652-48d7-8f38-1d8667fc29ca"]
    assert ev["variable_CDR_UUID"] == "0576a09b-7652-48d7-8f38-1d8667fc29ca"
    assert ev["variable_originate_disposition"] == "SUCCESS"
    assert ev["variable_billmsec"] == "5039"
    assert ev["variable_rtp_audio_in_media_packet_count"] == "250"
    assert "variable_last_bridge_hangup_cause" not in ev     # empty fields omitted
    busy = parsed["11111111-2222-3333-4444-555555555555"]
    assert busy["variable_last_bridge_proto_specific_hangup_cause"] == "sip:486"


async def test_sweep_finalises_only_unfinalised_and_always_deletes(call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising",
                        lambda session, uuid: uuid == "0576a09b-7652-48d7-8f38-1d8667fc29ca")
    sent = []

    async def api(cmd):
        sent.append(cmd)
        return FIXTURE if cmd.startswith("hash_dump") else "+OK"

    n = await leg_events.sweep_lost_cdrs(api, lambda: None)
    assert n == 1
    assert len(call_end.conns) == 1
    assert await call_end.conns[0].get_variable("ANSWEREDTIME") == "5"
    deletes = sorted(c for c in sent if c.startswith("hash delete/"))
    assert deletes == ["hash delete/rswitch_cdr/0576a09b-7652-48d7-8f38-1d8667fc29ca",
                       "hash delete/rswitch_cdr/11111111-2222-3333-4444-555555555555"]


async def test_finalise_if_lost_deletes_hash_entry(call_end, monkeypatch):
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: False)
    sent = []

    async def api(cmd):
        sent.append(cmd)
        return "+OK"

    await leg_events.finalise_if_lost(caller_event(), lambda: None, api_call=api)
    assert sent == ["hash delete/rswitch_cdr/a1"]


def test_hangup_store_keeps_answer_epoch():
    from call_control import flows
    assert "answer_epoch" in flows.HANGUP_HASH_VARS
    assert "${answer_epoch}" in flows.HANGUP_HASH_FIELDS
    # Appended last, so entries stored by the previous engine still parse.
    assert flows.HANGUP_HASH_VARS[-1] == "answer_epoch"


async def test_sweep_early_media_call_is_not_billed(call_end, monkeypatch):
    # RG 14 Dec: credit cap hung up a ringing call (183 only) while the engine was down.
    dump = ("D/rswitch_cdr_e1/SUCCESS|0|6|||ALLOTTED_TIMEOUT||||\n"        # old entry, no epoch
            "D/rswitch_cdr_e2/SUCCESS|0|5|||ALLOTTED_TIMEOUT|||||0\n")     # new entry, epoch 0
    monkeypatch.setattr(leg_events, "_needs_finalising", lambda session, uuid: True)

    async def api(cmd):
        return dump if cmd.startswith("hash_dump") else "+OK"

    assert await leg_events.sweep_lost_cdrs(api, lambda: None) == 2
    for conn in call_end.conns:
        assert await conn.get_variable("DIALSTATUS") != "ANSWER"
        assert await conn.get_variable("ANSWEREDTIME") == ""
