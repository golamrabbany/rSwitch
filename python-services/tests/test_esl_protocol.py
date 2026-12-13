"""EslConnection: the per-call ESL outbound socket that replaces FastAGI.

FreeSWITCH connects to the engine; the engine sends `connect` and gets the
channel data back, subscribes to its own channel's events, and drives the call
with `sendmsg ... execute`. These tests play FreeSWITCH's side of the wire.
"""

import asyncio
import re
from urllib.parse import quote

import pytest

from call_control.esl_protocol import EslConnection


class FakeWriter:
    def __init__(self):
        self.data = bytearray()
        self.closed = False

    def write(self, b):
        self.data.extend(b)

    async def drain(self):
        pass

    def close(self):
        self.closed = True

    @property
    def text(self):
        return self.data.decode()


def reply(text="+OK", extra=None):
    lines = ["Content-Type: command/reply", f"Reply-Text: {text}"]
    for k, v in (extra or {}).items():
        lines.append(f"{k}: {quote(v, safe='')}")
    return ("\n".join(lines) + "\n\n").encode()


def event(headers):
    body = "".join(f"{k}: {quote(v, safe='')}\n" for k, v in headers.items()) + "\n"
    return (f"Content-Length: {len(body)}\nContent-Type: text/event-plain\n\n{body}").encode()


CHANNEL_DATA = {
    "Channel-Name": "sofia/internal/1001@rswitch.local",
    "Unique-ID": "a-leg-uuid",
    "Caller-Destination-Number": "8801711+",
    "Caller-Caller-ID-Number": "1001",
    "Caller-Caller-ID-Name": "Desk",
    "variable_rswitch_script": "route_outbound",
    "variable_sip_auth_username": "1001",
}


def connected_reader():
    """A reader pre-loaded with the replies to connect/myevents/linger/event."""
    r = asyncio.StreamReader()
    r.feed_data(reply("+OK", CHANNEL_DATA))
    r.feed_data(reply("+OK Events Enabled"))
    r.feed_data(reply("+OK will linger"))
    r.feed_data(reply("+OK event listener enabled plain"))
    return r


async def make_conn():
    r, w = connected_reader(), FakeWriter()
    conn = EslConnection(r, w)
    await conn.connect()
    return conn, r, w


async def wait_for_written(w, pattern, timeout=1.0):
    async def _poll():
        while True:
            m = re.search(pattern, w.text)
            if m:
                return m
            await asyncio.sleep(0.001)
    return await asyncio.wait_for(_poll(), timeout)


async def test_connect_parses_channel_data():
    conn, _, _ = await make_conn()
    assert conn.get_script() == "route_outbound"
    assert conn.get_extension() == "8801711+"
    assert conn.get_caller_id() == "1001"
    assert conn.get_caller_id_name() == "Desk"
    assert conn.get_unique_id() == "a-leg-uuid"
    assert conn.get_channel() == "sofia/internal/1001@rswitch.local"


async def test_connect_subscribes_events():
    _, _, w = await make_conn()
    assert w.text.startswith("connect\n\n")
    assert "myevents\n\n" in w.text
    assert "linger\n\n" in w.text
    assert "event plain CHANNEL_EXECUTE_COMPLETE CHANNEL_HANGUP_COMPLETE\n\n" in w.text


async def test_execute_sends_sendmsg_and_waits_for_matching_application_uuid():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("playback", "/s/x.wav"))
    m = await wait_for_written(w, r"Event-UUID: (\S+)\n\n")
    uuid = m.group(1)
    assert "call-command: execute\nexecute-app-name: playback\nexecute-app-arg: /s/x.wav\n" in w.text
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": "someone-else"}))
    await asyncio.sleep(0.01)
    assert not task.done()
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid,
                       "Application": "playback"}))
    ev = await asyncio.wait_for(task, 1)
    assert ev["Application"] == "playback"


async def test_execute_merges_variables():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("bridge", "sofia/gateway/trunk-both-4/880171"))
    uuid = (await wait_for_written(w, r"Event-UUID: (\S+)\n\n")).group(1)
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid,
                       "variable_originate_disposition": "USER_BUSY"}))
    await asyncio.wait_for(task, 1)
    assert await conn.get_variable("originate_disposition") == "USER_BUSY"


async def test_execute_returns_empty_when_freeswitch_disconnects():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("bridge", "x"))
    await wait_for_written(w, r"Event-UUID: (\S+)\n\n")
    r.feed_eof()
    assert await asyncio.wait_for(task, 1) == {}


async def test_set_variable_is_local_and_tracks_route_action():
    conn, _, w = await make_conn()
    before = len(w.data)
    await conn.set_variable("ROUTE_ACTION", "REJECT")
    await conn.set_variable("ROUTE_CLI_NAME", "A B")
    assert len(w.data) == before
    assert conn.route_action == "REJECT"
    assert conn.local_vars["ROUTE_CLI_NAME"] == "A B"
    assert await conn.get_variable("ROUTE_CLI_NAME") == "A B"


async def test_verbose_writes_nothing():
    conn, _, w = await make_conn()
    before = len(w.data)
    await conn.verbose("rSwitch: hello")
    assert len(w.data) == before


async def test_get_sip_username_digest_then_acl():
    conn, _, _ = await make_conn()
    assert conn.get_sip_username() == "1001"
    conn.channel_vars.pop("variable_sip_auth_username")
    conn.channel_vars["variable_sip_acl_token"] = "bob@rswitch.local"
    assert conn.get_sip_username() == "bob"
    conn.channel_vars.pop("variable_sip_acl_token")
    assert conn.get_sip_username() is None


async def test_wait_for_hangup_returns_event_and_merges_variables():
    conn, r, _ = await make_conn()
    task = asyncio.create_task(conn.wait_for_hangup(timeout=1))
    r.feed_data(event({"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_billmsec": "61999"}))
    ev = await asyncio.wait_for(task, 1)
    assert ev["Event-Name"] == "CHANNEL_HANGUP_COMPLETE"
    assert await conn.get_variable("CALL_BILLSEC") == "61"


async def test_hangup_event_that_arrived_during_execute_is_not_lost():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("bridge", "x"))
    uuid = (await wait_for_written(w, r"Event-UUID: (\S+)\n\n")).group(1)
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_duration": "9"}))
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid}))
    await asyncio.wait_for(task, 1)
    ev = await asyncio.wait_for(conn.wait_for_hangup(timeout=1), 1)
    assert ev["variable_duration"] == "9"


async def test_playback_and_wait_map_to_freeswitch_apps():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.exec("Playback", "ss-noservice"))
    uuid = (await wait_for_written(w, r"Event-UUID: (\S+)\n\n")).group(1)
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid}))
    await asyncio.wait_for(task, 1)
    assert "execute-app-name: playback\nexecute-app-arg: /usr/share/freeswitch/sounds/rswitch/ss-noservice.wav\n" in w.text

    task = asyncio.create_task(conn.exec("Wait", "0.5"))
    uuid2 = (await wait_for_written(w, r"execute-app-name: sleep\nexecute-app-arg: 500\nEvent-UUID: (\S+)\n\n")).group(1)
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid2}))
    await asyncio.wait_for(task, 1)


# --- a channel that is already gone must not hang the flow ----------------------

async def test_execute_after_hangup_returns_immediately():
    conn, r, w = await make_conn()
    r.feed_data(event({"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_hangup_cause": "INVALID_GATEWAY"}))
    await asyncio.wait_for(conn.wait_for_hangup(timeout=1), 1)
    before = len(w.data)
    assert await asyncio.wait_for(conn.execute("hangup"), 1) == {}
    assert len(w.data) == before   # nothing sent to a dead channel


async def test_execute_refused_by_freeswitch_returns_immediately():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("playback", "/x.wav"))
    await wait_for_written(w, r"Event-UUID: (\S+)\n\n")
    r.feed_data(reply("-ERR invalid session id [a-leg-uuid]"))
    assert await asyncio.wait_for(task, 1) == {}


async def test_hangup_while_waiting_for_an_app_that_never_completes(monkeypatch):
    # FreeSWITCH accepted the sendmsg but the channel hung up before running it:
    # no EXECUTE_COMPLETE will ever come. Give up shortly after the hangup.
    from call_control import esl_protocol
    monkeypatch.setattr(esl_protocol, "_AFTER_HANGUP_GRACE", 0.05)
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.execute("bridge", "x"))
    await wait_for_written(w, r"Event-UUID: (\S+)\n\n")
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_HANGUP_COMPLETE"}))
    assert await asyncio.wait_for(task, 1) == {}
    # ...and the hangup event is still there for finish().
    assert (await asyncio.wait_for(conn.wait_for_hangup(timeout=1), 1))["Event-Name"] == "CHANNEL_HANGUP_COMPLETE"


async def test_api_returns_body_and_keeps_events():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.api("uuid_setvar a-leg-uuid x y"))
    await wait_for_written(w, r"api uuid_setvar a-leg-uuid x y\n\n")
    r.feed_data(event({"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_duration": "3"}))
    body = b"+OK\n"
    r.feed_data(b"Content-Type: api/response\nContent-Length: " + str(len(body)).encode() + b"\n\n" + body)
    assert await asyncio.wait_for(task, 1) == "+OK\n"
    assert (await conn.wait_for_hangup(timeout=1))["variable_duration"] == "3"


async def test_api_rejects_multiline():
    conn, _, _ = await make_conn()
    with pytest.raises(ValueError):
        await conn.api("status\n\napi shutdown")


# --- broadcast: prompts and DTMF -------------------------------------------------

async def _complete(r, w, extra=None):
    uuid = (await wait_for_written(w, r"Event-UUID: (\S+)\n\n")).group(1)
    r.feed_data(reply())
    r.feed_data(event({"Event-Name": "CHANNEL_EXECUTE_COMPLETE", "Application-UUID": uuid, **(extra or {})}))


async def test_get_data_returns_collected_digits():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.get_data("/v/q1.wav", 10000, 1))
    await _complete(r, w, {"variable_rswitch_dtmf": "1"})
    assert await asyncio.wait_for(task, 1) == "1"
    assert ("execute-app-name: play_and_get_digits\n"
            "execute-app-arg: 1 1 1 10000 # /v/q1.wav silence_stream://250 rswitch_dtmf \\d+\n") in w.text


async def test_get_data_accepts_fewer_digits_than_the_maximum():
    # AGI GET DATA had no minimum: "1#" on a 2-digit question was the answer "1".
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.get_data("/v/q1.wav", 10000, 2))
    await _complete(r, w, {"variable_rswitch_dtmf": "1"})
    assert await asyncio.wait_for(task, 1) == "1"
    assert "execute-app-arg: 1 2 1 10000 # /v/q1.wav" in w.text


async def test_get_data_timeout_returns_empty():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.get_data("/v/q1.wav", 5000, 1))
    await _complete(r, w)
    assert await asyncio.wait_for(task, 1) == ""


async def test_get_data_does_not_return_a_previous_answer():
    conn, r, w = await make_conn()
    conn.channel_vars["variable_rswitch_dtmf"] = "9"
    task = asyncio.create_task(conn.get_data("/v/q2.wav", 5000, 1))
    await _complete(r, w)
    assert await asyncio.wait_for(task, 1) == ""


async def test_stream_file_plays_the_voice_file():
    conn, r, w = await make_conn()
    task = asyncio.create_task(conn.stream_file("promo_42"))
    await _complete(r, w)
    await asyncio.wait_for(task, 1)
    assert "execute-app-arg: /var/spool/rswitch/voicebroadcast/promo_42.wav\n" in w.text


@pytest.mark.parametrize("raw,expected", [
    ("promo_42", "/var/spool/rswitch/voicebroadcast/promo_42.wav"),
    ("/var/spool/asterisk/voicebroadcast/promo_42", "/var/spool/rswitch/voicebroadcast/promo_42.wav"),
    ("/var/spool/asterisk/voicebroadcast/q1.wav", "/var/spool/rswitch/voicebroadcast/q1.wav"),
    ("/srv/other/x.wav", "/srv/other/x.wav"),
])
def test_voice_file_path_rules(raw, expected):
    from call_control.esl_protocol import voice_file_path
    assert voice_file_path(raw) == expected
