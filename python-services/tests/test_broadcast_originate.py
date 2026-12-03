"""Voice broadcast dials through FreeSWITCH (`bgapi originate`), not Asterisk .call files.

The answered leg lands in the engine's ESL server (rswitch_script=broadcast_call)
and runs the unchanged BroadcastCallHandler. Only ids travel on the channel; the
voice file and survey JSON are loaded from the DB by the flow (JSON cannot go in
a {...} variable block).
"""

from types import SimpleNamespace

import pytest

from broadcast import tasks
from broadcast.formatting import build_originate_command
from call_control.dialstring import UnsafeDialTarget

NUMBER = SimpleNamespace(id=3, phone_number="01714101351")


def broadcast(**kw):
    base = dict(id=9, type="simple", survey_config={"version": 2, "questions": []},
                caller_id_name="RG", caller_id_number="0960", retry_attempts=0,
                retry_delay=300, ring_timeout=30, user_id=42, sip_account_id=7)
    base.update(kw)
    return SimpleNamespace(**base)


def test_originate_command_carries_ids_not_json():
    cmd = build_originate_command(NUMBER, broadcast(), "sofia/gateway/trunk-both-4/8801714101351",
                                  outgoing_trunk_id=4, reseller_id=5, engine_esl_addr="127.0.0.1:8084")
    assert cmd == (
        "originate {rswitch_script=broadcast_call,BROADCAST_ID=9,BROADCAST_NUMBER_ID=3,"
        "BROADCAST_TYPE=simple,BROADCAST_CALLEE=01714101351,RSWITCH_USER_ID=42,"
        "RSWITCH_SIP_ACCOUNT_ID=7,RSWITCH_OUTGOING_TRUNK_ID=4,RSWITCH_RESELLER_ID=5,"
        "originate_timeout=30,originate_retries=1,originate_retry_sleep_ms=300000,"
        "origination_caller_id_number=0960}"
        "sofia/gateway/trunk-both-4/8801714101351 &socket(127.0.0.1:8084 async full)"
    )
    assert "SURVEY_CONFIG" not in cmd and "VOICE_FILE" not in cmd


def test_reseller_blank_when_none():
    cmd = build_originate_command(NUMBER, broadcast(), "sofia/gateway/trunk-both-4/1",
                                  outgoing_trunk_id=4, reseller_id=None, engine_esl_addr="e:1")
    assert "RSWITCH_RESELLER_ID=," in cmd


def test_unsafe_value_refused():
    with pytest.raises(UnsafeDialTarget):
        build_originate_command(SimpleNamespace(id=3, phone_number="880,sofia/gateway/x/1"), broadcast(),
                                "sofia/gateway/trunk-both-4/1", outgoing_trunk_id=4, reseller_id=None,
                                engine_esl_addr="e:1")


def test_retries_and_timeout_mapped():
    cmd = build_originate_command(NUMBER, broadcast(retry_attempts=2, ring_timeout=25, retry_delay=60),
                                  "sofia/gateway/trunk-both-4/1", outgoing_trunk_id=4, reseller_id=None,
                                  engine_esl_addr="e:1")
    # Asterisk's MaxRetries=2 meant 3 dials; FreeSWITCH's originate_retries is
    # the TOTAL number of tries (1-100; 0 is ignored), so it is retries + 1.
    assert "originate_timeout=25,originate_retries=3,originate_retry_sleep_ms=60000" in cmd


def test_missing_caller_id_uses_the_old_default():
    cmd = build_originate_command(NUMBER, broadcast(caller_id_number=None), "sofia/gateway/trunk-both-4/1",
                                  outgoing_trunk_id=4, reseller_id=None, engine_esl_addr="e:1")
    assert "origination_caller_id_number=0000" in cmd


class FakeEsl:
    def __init__(self):
        self.commands = []

    def api(self, command):
        self.commands.append(command)
        return "+OK Job-UUID: 1234"


def test_originate_sends_bgapi():
    esl = FakeEsl()
    ok = tasks._originate(esl, NUMBER, broadcast(), "sofia/gateway/trunk-both-4/8801714101351", 4, None)
    assert ok is True
    [cmd] = esl.commands
    assert cmd.startswith("bgapi originate {rswitch_script=broadcast_call,")


def test_originate_failure_reply_is_false():
    esl = FakeEsl()
    esl.api = lambda c: "-ERR no reply"
    assert tasks._originate(esl, NUMBER, broadcast(), "sofia/gateway/trunk-both-4/1", 4, None) is False


# --- the route row's id is not the trunk's id ------------------------------------
# _select_trunk returns `tr.*` (trunk_routes) plus trunk columns; the dispatcher
# used `trunk.id`, which is the ROUTE id, so it dialled a non-existent gateway
# (and would have billed the wrong trunk). Found by the Plan 3 e2e run.

def test_trunk_target_uses_the_trunk_id_not_the_route_id():
    row = SimpleNamespace(id=137, tid=91, direction="both")
    assert tasks._trunk_target(row) == ("trunk-both-91", 91)


def test_select_trunk_returns_the_trunk_id():
    import inspect
    assert "t.id AS tid" in inspect.getsource(tasks._select_trunk)
