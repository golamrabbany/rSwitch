"""Live listening via mod_audio_stream (replaces ChanSpy + AudioSocket).

FreeSWITCH forks the caller leg's audio as ONE stereo L16 stream (caller left,
callee right) to the engine's /ws/fs-audio/<stream_id>. The engine splits each
frame and feeds the existing ListenSessionManager, so the browser protocol
(SIDE_LEFT/SIDE_RIGHT markers) is unchanged. Listening must never affect the call.
"""

import asyncio
import time

import pytest

from monitoring import fs_listen
from monitoring.listen_manager import SIDE_LEFT, SIDE_RIGHT, ListenSessionManager


class Browser:
    def __init__(self):
        self.bytes, self.json, self.closed = [], [], False

    async def send_bytes(self, b):
        self.bytes.append(b)

    async def send_json(self, m):
        self.json.append(m)

    async def close(self, code=1000):
        self.closed = True


class FsSocket:
    """The audio WebSocket as FreeSWITCH's mod_audio_stream drives it."""

    def __init__(self, frames, token=None, stream_id="s1"):
        if token is None:
            token = fs_listen.stream_token("s3cret", stream_id, now=int(time.time()))
        self.query_params = {"token": token}
        self._msgs = [{"type": "websocket.receive", "text": '{"meta":1}'}]
        self._msgs += [{"type": "websocket.receive", "bytes": f} for f in frames]
        self._msgs.append({"type": "websocket.disconnect"})
        self.accepted, self.close_code = False, None

    async def accept(self):
        self.accepted = True

    async def close(self, code=1000):
        self.close_code = code

    async def receive(self):
        return self._msgs.pop(0)


class Esl:
    def __init__(self):
        self.commands = []

    async def __call__(self, cmd):
        self.commands.append(cmd)
        return "+OK"


@pytest.fixture
def mgr():
    audits = []
    m = ListenSessionManager(max_sessions=3, audit_writer=lambda uid, lid, secs: audits.append((uid, lid)))
    m.audits = audits
    return m


def test_deinterleave_splits_channels():
    assert fs_listen.deinterleave(b"\x01\x00\x02\x00\x03\x00\x04\x00") == (b"\x01\x00\x03\x00", b"\x02\x00\x04\x00")


def test_deinterleave_drops_partial_sample():
    assert fs_listen.deinterleave(b"\x01\x00\x02\x00\x03") == (b"\x01\x00", b"\x02\x00")


async def test_bad_token_rejected(mgr):
    ws = FsSocket([], token="nope")
    await fs_listen.handle_audio_ws(ws, "s1", mgr, secret="s3cret")
    assert ws.close_code == 4401 and not ws.accepted


async def test_empty_secret_refuses_all(mgr):
    ws = FsSocket([], token="")
    await fs_listen.handle_audio_ws(ws, "s1", mgr, secret="")
    assert ws.close_code == 4401


async def test_frames_reach_both_sides_with_markers(mgr):
    browser = Browser()
    mgr.create("sess", browser, "s1", "s1-R", uid=7, linked_id="call-1")
    await fs_listen.handle_audio_ws(FsSocket([b"\x01\x00\x02\x00"]), "s1", mgr, secret="s3cret")
    assert SIDE_LEFT + b"\x01\x00" in browser.bytes
    assert SIDE_RIGHT + b"\x02\x00" in browser.bytes


async def test_mono_session_ignores_the_right_channel(mgr):
    browser = Browser()
    mgr.create("sess", browser, "s1", None, uid=7, linked_id="call-1")
    await fs_listen.handle_audio_ws(FsSocket([b"\x01\x00\x02\x00"]), "s1", mgr, secret="s3cret")
    assert browser.bytes == [SIDE_LEFT + b"\x01\x00"]


async def test_stream_close_ends_session_once(mgr):
    # FreeSWITCH closes the audio socket when the call ends: the browser is told,
    # and the listener's own teardown afterwards must not audit twice.
    browser = Browser()
    mgr.create("sess", browser, "s1", "s1-R", uid=7, linked_id="call-1")
    await fs_listen.handle_audio_ws(FsSocket([]), "s1", mgr, secret="s3cret")
    await mgr.teardown("sess")
    assert {"type": "call_ended"} in browser.json
    assert mgr.audits == [(7, "call-1")]


async def test_teardown_stops_stream_not_call(mgr):
    esl = Esl()
    browser = Browser()
    mgr.create("sess", browser, "s1", "s1-R", uid=7, linked_id="call-1")
    await fs_listen.start_stream(esl, mgr, caller_uuid="call-1", stream_id="s1",
                                 ws_base="ws://python-api:8000", secret="s3cret")
    await mgr.teardown("sess")
    await asyncio.sleep(0)
    start = esl.commands[0]
    assert start.startswith("uuid_audio_stream call-1 start ws://python-api:8000/ws/fs-audio/s1?token=")
    assert start.endswith(" stereo 8k")
    # The long-lived secret never appears in the URL (it would land in access logs).
    assert "s3cret" not in start
    assert esl.commands[-1] == "uuid_audio_stream call-1 stop"
    assert not any(c.startswith(("uuid_kill", "hupall", "uuid_transfer")) for c in esl.commands)


async def test_unsafe_ids_are_refused(mgr):
    esl = Esl()
    with pytest.raises(ValueError):
        await fs_listen.start_stream(esl, mgr, caller_uuid="call-1 stop", stream_id="s1",
                                     ws_base="ws://x", secret="s")
    assert esl.commands == []



# --- per-stream, short-lived audio tokens ------------------------------------------
# The URL ends up in uvicorn's access log (and FreeSWITCH's command log), so it
# carries a token valid for one stream for 30 s, never the secret itself.

def test_token_round_trip():
    tok = fs_listen.stream_token("k", "s1", now=1000)
    assert fs_listen.verify_stream_token(tok, "k", "s1", now=1010)


def test_token_expires():
    tok = fs_listen.stream_token("k", "s1", now=1000)
    assert not fs_listen.verify_stream_token(tok, "k", "s1", now=1031)


def test_token_is_bound_to_its_stream():
    tok = fs_listen.stream_token("k", "s1", now=1000)
    assert not fs_listen.verify_stream_token(tok, "k", "s2", now=1001)


@pytest.mark.parametrize("bad", ["", "abc", "1000.", ".dead", "x.y", "1000.00"])
def test_malformed_tokens_rejected(bad):
    assert not fs_listen.verify_stream_token(bad, "k", "s1", now=1000)


async def test_valid_token_for_unknown_stream_rejected(mgr):
    ws = FsSocket([], stream_id="ghost")
    await fs_listen.handle_audio_ws(ws, "ghost", mgr, secret="s3cret")
    assert ws.close_code == 4401 and not ws.accepted
