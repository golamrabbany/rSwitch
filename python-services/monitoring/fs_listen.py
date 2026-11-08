"""Live call listening over FreeSWITCH's mod_audio_stream (replaces ChanSpy + AudioSocket).

One listen session = one audio fork on the caller leg:
    uuid_audio_stream <caller_uuid> start ws://<engine>/ws/fs-audio/<stream_id>?token=... stereo 8k
FreeSWITCH sends stereo L16 frames (caller left, callee right). The engine splits
each frame and feeds ListenSessionManager.on_audio() under the session's left and
right ids (stream_id and stream_id + "-R"), so the browser protocol is unchanged.

Listening never touches the call: stopping a session only stops the fork
(`uuid_audio_stream ... stop`). When the call ends, FreeSWITCH closes the audio
socket and the browser is told `call_ended`, as the AudioSocket close did.
"""

import hashlib
import hmac
import logging
import re
import time

from shared.background import spawn

logger = logging.getLogger(__name__)

_SAFE_ID = re.compile(r"[A-Za-z0-9-]{1,64}")
# How long FreeSWITCH has to open the audio socket after the fork is started.
_TOKEN_TTL_SECONDS = 30


def stream_token(secret: str, stream_id: str, now: int) -> str:
    """`<expiry>.<hmac(stream_id:expiry)>`: valid for one stream, briefly.

    The audio URL lands in uvicorn's access log (and FreeSWITCH's command log),
    so it must never carry the long-lived secret itself."""
    exp = now + _TOKEN_TTL_SECONDS
    mac = hmac.new(secret.encode(), f"{stream_id}:{exp}".encode(), hashlib.sha256).hexdigest()
    return f"{exp}.{mac}"


def verify_stream_token(token: str, secret: str, stream_id: str, now: int) -> bool:
    if not secret or not token or "." not in token:
        return False
    exp_text, _, mac = token.partition(".")
    if not exp_text.isdecimal() or not mac or int(exp_text) < now:
        return False
    expected = hmac.new(secret.encode(), f"{stream_id}:{exp_text}".encode(), hashlib.sha256).hexdigest()
    return hmac.compare_digest(mac.encode(), expected.encode())


def right_id(stream_id: str) -> str:
    return f"{stream_id}-R"


def deinterleave(frame: bytes) -> tuple[bytes, bytes]:
    """Stereo L16 (2 bytes per sample, L/R interleaved) -> (left, right) mono.
    A trailing partial stereo sample is dropped."""
    usable = len(frame) - (len(frame) % 4)
    left = bytearray()
    right = bytearray()
    for i in range(0, usable, 4):
        left += frame[i:i + 2]
        right += frame[i + 2:i + 4]
    return bytes(left), bytes(right)


class _StreamStopper:
    """Registered as the session's 'writer': teardown calls close(), which stops
    the audio fork -- never the call."""

    def __init__(self, api_call, caller_uuid: str):
        self._api_call = api_call
        self._caller_uuid = caller_uuid

    def close(self) -> None:
        spawn(stop_stream(self._api_call, self._caller_uuid), name=f"listen-stop-{self._caller_uuid}")


async def start_stream(api_call, mgr, *, caller_uuid: str, stream_id: str, ws_base: str,
                       secret: str) -> str:
    """Ask FreeSWITCH to fork the caller leg's audio to /ws/fs-audio/<stream_id>."""
    if not _SAFE_ID.fullmatch(caller_uuid) or not _SAFE_ID.fullmatch(stream_id):
        raise ValueError("unsafe call or stream id")
    token = stream_token(secret, stream_id, now=int(time.time()))
    url = f"{ws_base.rstrip('/')}/ws/fs-audio/{stream_id}?token={token}"
    reply = await api_call(f"uuid_audio_stream {caller_uuid} start {url} stereo 8k")
    mgr.on_connect(stream_id, _StreamStopper(api_call, caller_uuid))
    return reply


async def stop_stream(api_call, caller_uuid: str) -> None:
    if not _SAFE_ID.fullmatch(caller_uuid):
        return
    try:
        await api_call(f"uuid_audio_stream {caller_uuid} stop")
    except Exception as e:
        logger.debug(f"stopping audio stream on {caller_uuid}: {e}")


async def handle_audio_ws(ws, stream_id: str, mgr, *, secret: str) -> None:
    """The WebSocket FreeSWITCH's mod_audio_stream connects to."""
    token = ws.query_params.get("token", "")
    # A valid token, for a stream that belongs to a listen session in progress.
    if (not verify_stream_token(token, secret, stream_id, now=int(time.time()))
            or mgr.session_id_for_uuid(stream_id) is None):
        await ws.close(code=4401)
        return
    await ws.accept()
    session_id = mgr.session_id_for_uuid(stream_id)
    has_right = mgr.session_id_for_uuid(right_id(stream_id)) is not None
    frames = 0
    try:
        while True:
            msg = await ws.receive()
            if msg.get("type") == "websocket.disconnect":
                break
            frame = msg.get("bytes")
            if not frame:
                continue  # mod_audio_stream sends JSON metadata as text first
            frames += 1
            left, right = deinterleave(frame)
            await mgr.on_audio(stream_id, left)
            if has_right:
                await mgr.on_audio(right_id(stream_id), right)
    finally:
        logger.info(f"audio stream {stream_id} closed after {frames} frames")
        # The call ended (or the fork stopped): tell the browser and tear down once.
        if session_id and mgr.session_id_for_uuid(stream_id) == session_id:
            await mgr.end_from_call(session_id)
