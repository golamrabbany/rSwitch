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
from call_control.flows import HANGUP_HASH_REALM, HANGUP_HASH_VARS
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


async def _esl(command: str) -> str:
    from monitoring.fs_monitor import esl_api
    s = get_settings()
    return await esl_api(s.fs_esl_host, s.fs_esl_port, s.fs_esl_password, command)


def parse_hash_dump(text: str, realm: str = HANGUP_HASH_REALM) -> dict[str, dict]:
    """`hash_dump all <realm>` -> {cdr_uuid: hangup-event-shaped dict}.

    Lines look like `D/<realm>_<key>/<value>` (realm and key joined by '_');
    the value is the HANGUP_HASH_VARS joined by '|'. Empty fields are omitted.
    """
    out = {}
    prefix = f"D/{realm}_"
    for line in text.splitlines():
        if not line.startswith(prefix) or "/" not in line[len(prefix):]:
            continue
        key, _, value = line[len(prefix):].partition("/")
        fields = value.split("|")
        event = {"Event-Name": "CHANNEL_HANGUP_COMPLETE", "variable_CDR_UUID": key}
        for name, val in zip(HANGUP_HASH_VARS, fields):
            if val:
                event[f"variable_{name}"] = val
        out[key] = event
    return out


async def sweep_lost_cdrs(api_call, session_factory) -> int:
    """Finalise CDRs of calls that ended while the engine was down, then forget them.

    Runs on every listener (re)connect, after the same grace as finalise_if_lost so
    a call that just ended is left to its flow. Returns how many it finalised.
    """
    await asyncio.sleep(_FINALISE_GRACE)
    try:
        dump = await api_call(f"hash_dump all {HANGUP_HASH_REALM}")
    except Exception as e:
        logger.warning(f"CDR sweep: could not read FreeSWITCH's hangup store: {e}")
        return 0
    finalised = 0
    for cdr_uuid, event in parse_hash_dump(dump).items():
        session = session_factory()
        try:
            if _needs_finalising(session, cdr_uuid):
                logger.warning(f"CDR {cdr_uuid}: caller hung up while the engine was down; "
                               f"finalising from FreeSWITCH's stored hangup details")
                await _call_end.handle(VarsConnection(event), session)
                finalised += 1
        finally:
            close = getattr(session, "close", None)
            if close:
                close()
            await _forget(api_call, cdr_uuid)
    return finalised


async def _forget(api_call, cdr_uuid: str) -> None:
    try:
        await api_call(f"hash delete/{HANGUP_HASH_REALM}/{cdr_uuid}")
    except Exception as e:
        logger.debug(f"hash delete {cdr_uuid}: {e}")


async def finalise_if_lost(event: dict, session_factory, api_call=None) -> None:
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
        # Seen live: FreeSWITCH no longer needs to remember this call.
        await _forget(api_call or _esl, cdr_uuid)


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
        # Calls that hung up while we were away are only in FreeSWITCH's store now.
        spawn(sweep_lost_cdrs(_esl, session_factory), name="cdr-sweep")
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
