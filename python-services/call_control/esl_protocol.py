"""FreeSWITCH Event Socket, outbound mode: one TCP connection per call.

Replaces FastAGI (agi_protocol.py). The dialplan runs
`socket <engine>:8084 async full`; FreeSWITCH connects to the engine, which:

1. sends `connect` and receives the channel's data as reply headers;
2. sends `myevents` (only this call's events), `linger` (keep the socket after
   hangup so CHANNEL_HANGUP_COMPLETE, with the final billing variables, still
   arrives) and `event plain ...` (the two event types the engine waits on);
3. drives the call with `sendmsg` / `call-command: execute`, waiting for the
   CHANNEL_EXECUTE_COMPLETE whose Application-UUID matches the Event-UUID sent.

Wire format: header blocks of `Name: value` lines ending in a blank line. A
`Content-Length` header means a body of that many bytes follows; for
`text/event-plain` that body is itself a header block. Values are URL-encoded.

`set_variable` is local only (no round-trip, unlike AGI's SET VARIABLE): the
flow runner pushes what FreeSWITCH needs onto the channel or dialled leg.
"""

import asyncio
import logging
import os
import uuid as uuid_lib
from typing import Optional
from urllib.parse import unquote

from call_control.fs_vars import sip_username, translate
from shared.config import get_settings

logger = logging.getLogger(__name__)

_SUBSCRIBED_EVENTS = "CHANNEL_EXECUTE_COMPLETE CHANNEL_HANGUP_COMPLETE"
# Once the channel has hung up, how long to still wait for an app's
# EXECUTE_COMPLETE (FreeSWITCH sends it for an app interrupted by the hangup,
# but never for one it accepted and then could not start).
_AFTER_HANGUP_GRACE = 2.0


def _parse_block(text: str) -> dict[str, str]:
    headers: dict[str, str] = {}
    for line in text.split("\n"):
        if not line or ":" not in line:
            continue
        key, _, value = line.partition(":")
        headers[key.strip()] = unquote(value.strip())
    return headers


class EslConnection:
    """One call, as seen through an ESL outbound socket. Satisfies CallConnection."""

    def __init__(self, reader: asyncio.StreamReader, writer: asyncio.StreamWriter):
        self.reader = reader
        self.writer = writer
        self.channel_vars: dict[str, str] = {}
        self.local_vars: dict[str, str] = {}
        self.route_action: Optional[str] = None
        self._events: list[dict[str, str]] = []
        self._hangup_event: Optional[dict[str, str]] = None
        self._eof = False
        self._closed = False

    # --- session setup -------------------------------------------------------

    async def connect(self) -> None:
        reply = await self._command("connect")
        self.channel_vars = {k: v for k, v in reply.items()
                             if k not in ("Content-Type", "Reply-Text")}
        await self._command("myevents")
        await self._command("linger")
        await self._command(f"event plain {_SUBSCRIBED_EVENTS}")

    # --- channel identity (CallConnection) -------------------------------------

    def get_script(self) -> str:
        return self.channel_vars.get("variable_rswitch_script", "")

    def get_channel(self) -> str:
        return self.channel_vars.get("Channel-Name", "")

    def get_extension(self) -> str:
        return self.channel_vars.get("Caller-Destination-Number", "")

    def get_caller_id(self) -> str:
        return self.channel_vars.get("Caller-Caller-ID-Number", "")

    def get_caller_id_name(self) -> str:
        return self.channel_vars.get("Caller-Caller-ID-Name", "")

    def get_unique_id(self) -> str:
        return self.channel_vars.get("Unique-ID", "")

    def get_sip_username(self) -> Optional[str]:
        return sip_username(self.channel_vars)

    # --- variables -------------------------------------------------------------

    async def get_variable(self, name: str) -> Optional[str]:
        return translate(name, self.channel_vars, self.local_vars)

    async def set_variable(self, name: str, value: str) -> None:
        if name == "ROUTE_ACTION":
            self.route_action = str(value)
        self.local_vars[name] = str(value)

    # --- applications ----------------------------------------------------------

    async def exec(self, application: str, *args: str) -> str:
        """Asterisk application names, as the handlers call them."""
        app = application.lower()
        if app == "playback":
            await self.execute("playback", sound_path(args[0] if args else ""))
        elif app == "wait":
            seconds = float(args[0]) if args else 0
            await self.execute("sleep", str(int(seconds * 1000)))
        else:
            await self.execute(app, ",".join(args))
        return ""

    async def stream_file(self, path: str) -> None:
        """Play a broadcast prompt (AGI STREAM FILE)."""
        await self.execute("playback", voice_file_path(path))

    async def get_data(self, path: str, timeout_ms: int, max_digits: int) -> str:
        """Play a prompt and collect DTMF (AGI GET DATA). '' if nothing was pressed."""
        self.channel_vars.pop("variable_rswitch_dtmf", None)
        await self.execute(
            "play_and_get_digits",
            f"1 {int(max_digits)} 1 {int(timeout_ms)} # {voice_file_path(path)} "  # min 1, as GET DATA
            f"silence_stream://250 rswitch_dtmf \\d+",
        )
        return self.channel_vars.get("variable_rswitch_dtmf", "")

    async def verbose(self, message: str, level: int = 1) -> None:
        logger.info(message)

    async def answer(self) -> None:
        await self.execute("answer")

    async def hangup(self) -> None:
        await self.execute("hangup")

    async def execute(self, app: str, arg: str = "") -> dict[str, str]:
        """Run a dialplan application on this channel and wait for it to finish.

        Returns the CHANNEL_EXECUTE_COMPLETE event, or {} when the channel is gone
        (already hung up, command refused, or FreeSWITCH disconnected) -- a flow
        must never wait forever on a dead channel.
        """
        if self._hangup_event is not None or self._eof:
            return {}
        event_uuid = str(uuid_lib.uuid4())
        lines = ["sendmsg", "call-command: execute", f"execute-app-name: {app}"]
        if arg:
            lines.append(f"execute-app-arg: {arg}")
        lines.append(f"Event-UUID: {event_uuid}")
        reply = await self._command("\n".join(lines))
        if not reply or reply.get("Reply-Text", "").startswith("-ERR"):
            return {}

        def done(e):
            return (e.get("Event-Name") == "CHANNEL_EXECUTE_COMPLETE"
                    and e.get("Application-UUID") == event_uuid)

        event = await self._wait_event(done, stop_on_hangup=True)
        if event is None and self._hangup_event is not None:
            try:
                event = await asyncio.wait_for(self._wait_event(done), _AFTER_HANGUP_GRACE)
            except asyncio.TimeoutError:
                event = None
        return event or {}

    async def api(self, command: str) -> str:
        """Run an API command (e.g. uuid_setvar) over this socket; return its body.
        Events that arrive meanwhile are queued, as for execute()."""
        if "\n" in command or "\r" in command:
            raise ValueError("ESL command must be a single line")
        if self._eof:
            return ""
        try:
            self.writer.write(f"api {command}\n\n".encode())
            await self.writer.drain()
        except (ConnectionResetError, BrokenPipeError):
            self._eof = True
            return ""
        while True:
            msg = await self._read_message()
            if msg is None:
                return ""
            if msg.get("Content-Type") == "api/response":
                return msg.get("_body", "")
            self._take(msg)

    async def wait_for_hangup(self, timeout: float = 14400) -> dict[str, str]:
        """Wait for CHANNEL_HANGUP_COMPLETE (carries billsec, causes, RTP stats)."""
        if self._hangup_event is not None:
            return self._hangup_event
        try:
            event = await asyncio.wait_for(
                self._wait_event(lambda e: e.get("Event-Name") == "CHANNEL_HANGUP_COMPLETE"),
                timeout,
            )
        except asyncio.TimeoutError:
            logger.warning(f"ESL {self.get_unique_id()}: no hangup event after {timeout}s")
            return {}
        return event or {}

    def close(self) -> None:
        if not self._closed:
            self._closed = True
            try:
                self.writer.close()
            except Exception:
                pass

    # --- wire ------------------------------------------------------------------

    async def _command(self, text: str) -> dict[str, str]:
        """Send one command; return its command/reply, queueing any events seen first."""
        try:
            self.writer.write(f"{text}\n\n".encode())
            await self.writer.drain()
        except (ConnectionResetError, BrokenPipeError):
            self._eof = True
            return {}
        while True:
            msg = await self._read_message()
            if msg is None:
                return {}
            if msg.get("Content-Type") == "command/reply":
                return msg
            self._take(msg)

    async def _wait_event(self, match, stop_on_hangup: bool = False) -> Optional[dict[str, str]]:
        """Next queued or incoming event matching `match`; None on EOF, or (with
        stop_on_hangup) as soon as the channel's hangup event is seen."""
        for i, queued in enumerate(self._events):
            if match(queued):
                return self._events.pop(i)
        while True:
            if stop_on_hangup and self._hangup_event is not None:
                return None
            msg = await self._read_message()
            if msg is None:
                return None
            event = self._take(msg)
            if event is not None and match(event):
                self._events.remove(event)
                return event

    def _take(self, msg: dict[str, str]) -> Optional[dict[str, str]]:
        """Absorb a non-reply message. Events are merged, queued and returned."""
        if msg.get("Content-Type") != "text/event-plain":
            return None  # disconnect notices, api responses: nothing to keep
        event = msg["_event"]
        for key, value in event.items():
            if key.startswith("variable_"):
                self.channel_vars[key] = value
        if event.get("Event-Name") == "CHANNEL_HANGUP_COMPLETE":
            self._hangup_event = event
        self._events.append(event)
        return event

    async def _read_message(self) -> Optional[dict[str, str]]:
        if self._eof:
            return None
        msg = await read_message(self.reader)
        if msg is None:
            self._eof = True
        return msg


async def read_message(reader: asyncio.StreamReader) -> Optional[dict[str, str]]:
    """Read one ESL message (header block + optional body); None on EOF.

    A text/event-plain body is parsed into headers["_event"]; any other body is
    kept as text in headers["_body"].
    """
    try:
        raw = await reader.readuntil(b"\n\n")
    except (asyncio.IncompleteReadError, ConnectionResetError, asyncio.LimitOverrunError):
        return None
    headers = _parse_block(raw.decode("utf-8", "replace"))
    length = headers.get("Content-Length")
    if length:
        try:
            body = await reader.readexactly(int(length))
        except (asyncio.IncompleteReadError, ConnectionResetError, ValueError):
            return None
        if headers.get("Content-Type") == "text/event-plain":
            headers["_event"] = _parse_block(body.decode("utf-8", "replace"))
        else:
            headers["_body"] = body.decode("utf-8", "replace")
    return headers


_LEGACY_VOICE_DIR = "/var/spool/asterisk/voicebroadcast/"


def voice_file_path(raw: str) -> str:
    """Broadcast voice file as stored (Asterisk style) -> a path FreeSWITCH can play.

    voice_files.file_path_asterisk is a bare name without extension; survey
    questions may carry an absolute Asterisk spool path. Both move to voice_path.
    """
    voice_dir = get_settings().voice_path.rstrip("/")
    path = raw or ""
    if path.startswith(_LEGACY_VOICE_DIR):
        path = f"{voice_dir}/{path[len(_LEGACY_VOICE_DIR):]}"
    elif not os.path.isabs(path):
        path = f"{voice_dir}/{path}"
    return path if "." in os.path.basename(path) else f"{path}.wav"


def sound_path(name: str) -> str:
    """Asterisk-style prompt name → FreeSWITCH file path."""
    if not name:
        return name
    if os.path.isabs(name):
        return name
    base = get_settings().sounds_path.rstrip("/")
    return f"{base}/{name}" if "." in os.path.basename(name) else f"{base}/{name}.wav"
