"""Trunk-leg RTP quality, from the trunk leg's own hangup event.

Asterisk pushed a hangup handler onto every dialled trunk leg ([set-jb] ->
[leg-qos]), which called the engine with that leg's stats. FreeSWITCH has no
per-leg dialplan, so the engine instead holds one inbound ESL connection,
subscribed to CHANNEL_HANGUP_COMPLETE for legs tagged rswitch_leg=trunk (the
flow runner tags them when it bridges), and hands each to the same
LegQosHandler.

Only answered legs are passed on. On failover both trunk legs carry the same
CDR_UUID; the failed leg has no audio, and letting it write would overwrite the
answering leg's stats with NULL if its event happened to arrive second.
"""

import asyncio
import logging

from sqlalchemy import text

from call_control.call_end_handler import CallEndHandler
from call_control.esl_protocol import read_message
from call_control.fs_vars import VarsConnection
from call_control.leg_qos_handler import LegQosHandler
from shared.background import spawn
from shared.config import get_settings
from shared.database import get_sync_session_factory

logger = logging.getLogger(__name__)

_leg_qos = LegQosHandler()
_call_end = CallEndHandler()
_RECONNECT_SECONDS = 5
# How long after the caller hangs up before checking whether the flow already
# finalised the CDR (it normally does within milliseconds).
_FINALISE_GRACE = 5.0


async def handle_leg_event(event: dict, session_factory) -> None:
    """Pass one hangup event to LegQosHandler if it is an answered trunk leg."""
    if event.get("Event-Name") != "CHANNEL_HANGUP_COMPLETE":
        return
    if event.get("variable_rswitch_leg") == "caller":
        # Off the read loop: it waits a few seconds before checking.
        spawn(finalise_if_lost(event, session_factory),
              name=f"finalise-{event.get('variable_CDR_UUID', '')}")
        return
    if event.get("variable_rswitch_leg") != "trunk":
        return
    if event.get("variable_answer_epoch", "0") in ("", "0"):
        return
    session = session_factory()
    try:
        await _leg_qos.handle(VarsConnection(event), session)
    finally:
        close = getattr(session, "close", None)
        if close:
            close()


async def finalise_if_lost(event: dict, session_factory) -> None:
    """Finalise the CDR from the caller's hangup event if the flow never did.

    The flow normally runs call_end the moment the caller hangs up. If the engine
    restarted mid-call, FreeSWITCH kept the call up but nobody was left to close
    the CDR: it would stay in_progress and the call would never be billed.
    """
    cdr_uuid = event.get("variable_CDR_UUID", "")
    if not cdr_uuid:
        return
    await asyncio.sleep(_FINALISE_GRACE)
    session = session_factory()
    try:
        if not _needs_finalising(session, cdr_uuid):
            return
        logger.warning(f"CDR {cdr_uuid}: call ended without the engine's flow; "
                       f"finalising from the hangup event")
        await _call_end.handle(VarsConnection(event), session)
    finally:
        close = getattr(session, "close", None)
        if close:
            close()


def _needs_finalising(session, cdr_uuid: str) -> bool:
    row = session.execute(
        text("""
            SELECT call_end FROM call_records
            WHERE uuid = :uuid AND call_start >= NOW() - INTERVAL 1 DAY
            LIMIT 1
        """),
        {"uuid": cdr_uuid},
    ).first()
    return row is not None and row.call_end is None


async def run_leg_event_listener() -> None:
    """Hold an inbound ESL subscription forever, reconnecting on failure."""
    settings = get_settings()
    while True:
        try:
            await _listen(settings.fs_esl_host, settings.fs_esl_port, settings.fs_esl_password)
        except Exception as e:
            logger.warning(f"leg event listener: {e}; reconnecting in {_RECONNECT_SECONDS}s")
        await asyncio.sleep(_RECONNECT_SECONDS)


async def _listen(host: str, port: int, password: str) -> None:
    reader, writer = await asyncio.open_connection(host, port)
    try:
        await read_message(reader)  # auth/request
        await _send(writer, f"auth {password}")
        reply = await read_message(reader)
        if not reply or not reply.get("Reply-Text", "").startswith("+OK"):
            raise ConnectionError(f"ESL auth rejected by {host}:{port}")
        await _send(writer, "event plain CHANNEL_HANGUP_COMPLETE")
        await read_message(reader)
        await _send(writer, "filter variable_rswitch_leg trunk")
        await read_message(reader)
        await _send(writer, "filter variable_rswitch_leg caller")
        await read_message(reader)
        logger.info(f"leg event listener connected to {host}:{port}")

        session_factory = get_sync_session_factory()
        while True:
            msg = await read_message(reader)
            if msg is None:
                raise ConnectionError("FreeSWITCH closed the event socket")
            event = msg.get("_event")
            if event:
                try:
                    await handle_leg_event(event, session_factory)
                except Exception as e:
                    logger.warning(f"leg event for {event.get('variable_CDR_UUID')}: {e}")
    finally:
        writer.close()


async def _send(writer, command: str) -> None:
    writer.write(f"{command}\n\n".encode())
    await writer.drain()
