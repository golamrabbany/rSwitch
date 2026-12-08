"""Synchronous FreeSWITCH ESL client for Celery tasks (replaces the AMI Hangup code).

Credit control and the blocked-reseller task hang up calls by FreeSWITCH UUID
with `uuid_kill`, all over one connection, as the AMI code batched its hangups.
"""

import logging
import re
import socket
from typing import Optional
from urllib.parse import unquote

from shared.config import get_settings

logger = logging.getLogger(__name__)

_UUID = re.compile(r"[A-Za-z0-9-]{1,64}")
_CAUSE = re.compile(r"[A-Z_]{1,40}")


class EslApi:
    def __init__(self, host: str, port: int, password: str, timeout: float = 5.0):
        self.host, self.port, self.password, self.timeout = host, port, password, timeout
        self._sock: Optional[socket.socket] = None
        self._buf = b""

    # --- public ---------------------------------------------------------------

    def api(self, command: str) -> str:
        """Run one API command and return FreeSWITCH's reply body."""
        self._check(command)
        try:
            self._open()
            return self._api(command)
        finally:
            self._close()

    def batch(self, commands: list[str]) -> list[str]:
        """Run API commands in order over ONE connection; return their reply bodies."""
        for command in commands:
            self._check(command)
        if not commands:
            return []
        try:
            self._open()
            return [self._api(command) for command in commands]
        finally:
            self._close()

    def kill(self, uuids: list[str], cause: str = "ALLOTTED_TIMEOUT") -> int:
        """`uuid_kill` each call over ONE connection; return how many FreeSWITCH confirmed."""
        if not _CAUSE.fullmatch(cause):
            raise ValueError(f"bad hangup cause {cause!r}")
        safe = [u for u in uuids if isinstance(u, str) and _UUID.fullmatch(u)]
        if len(safe) != len(uuids):
            logger.warning(f"ESL kill: ignored {len(uuids) - len(safe)} malformed uuid(s)")
        if not safe:
            return 0
        killed = 0
        try:
            self._open()
            for uuid in safe:
                reply = self._api(f"uuid_kill {uuid} {cause}")
                if reply.startswith("+OK"):
                    killed += 1
                else:
                    logger.info(f"ESL kill {uuid}: {reply.strip()}")
        finally:
            self._close()
        return killed

    # --- wire -------------------------------------------------------------------

    @staticmethod
    def _check(command: str) -> None:
        if "\n" in command or "\r" in command:
            raise ValueError("ESL command must be a single line")

    def _open(self) -> None:
        self._sock = socket.create_connection((self.host, self.port), timeout=self.timeout)
        self._buf = b""
        self._read()  # auth/request
        self._send(f"auth {self.password}")
        reply = self._read()
        if not reply[0].get("Reply-Text", "").startswith("+OK"):
            raise ConnectionError("ESL authentication rejected")

    def _api(self, command: str) -> str:
        self._check(command)
        self._send(f"api {command}")
        while True:
            headers, body = self._read()
            if headers.get("Content-Type") == "api/response":
                return body

    def _close(self) -> None:
        if self._sock is not None:
            try:
                self._sock.close()
            finally:
                self._sock = None

    def _send(self, line: str) -> None:
        self._sock.sendall(f"{line}\n\n".encode())

    def _read(self) -> tuple[dict, str]:
        while b"\n\n" not in self._buf:
            chunk = self._sock.recv(4096)
            if not chunk:
                raise ConnectionError("FreeSWITCH closed the connection")
            self._buf += chunk
        raw, self._buf = self._buf.split(b"\n\n", 1)
        headers = {}
        for line in raw.decode("utf-8", "replace").split("\n"):
            if ":" in line:
                k, _, v = line.partition(":")
                headers[k.strip()] = unquote(v.strip())
        length = int(headers.get("Content-Length", 0) or 0)
        while len(self._buf) < length:
            chunk = self._sock.recv(4096)
            if not chunk:
                raise ConnectionError("FreeSWITCH closed the connection")
            self._buf += chunk
        body, self._buf = self._buf[:length], self._buf[length:]
        return headers, body.decode("utf-8", "replace")


def from_settings() -> EslApi:
    s = get_settings()
    return EslApi(s.fs_esl_host, s.fs_esl_port, s.fs_esl_password)


def call_uuid(call: dict, context: str) -> Optional[str]:
    """The FreeSWITCH UUID in an rswitch:active_call:* entry, or None (logged).
    Entries written before the FreeSWITCH cutover carry only an Asterisk channel
    name: never guess from it, just skip the call."""
    uuid = call.get("uuid")
    if uuid:
        return uuid
    logger.warning(f"{context}: call has no FreeSWITCH uuid (pre-cutover call, channel="
                   f"{call.get('channel')!r}); cannot hang it up")
    return None


def kill_calls(uuids: list[str], cause: str = "ALLOTTED_TIMEOUT") -> int:
    """Hang up calls by FreeSWITCH UUID; never raises (callers are Celery tasks)."""
    if not uuids:
        return 0
    try:
        return from_settings().kill(uuids, cause)
    except Exception as e:
        logger.error(f"ESL kill of {len(uuids)} call(s) failed: {e}")
        return 0
