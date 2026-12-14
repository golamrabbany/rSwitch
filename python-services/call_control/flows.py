"""Call flows: what the Asterisk dialplan (extensions.conf, now removed) did, run by the engine.

FreeSWITCH's XML dialplan is evaluated before the call runs, so it cannot branch
on variables the routing handler sets mid-call. The dialplan therefore hands
every call to the engine (`socket ... async full`) and the branching lives here:

    [from-internal]  -> run_outbound()
    [from-trunk]     -> run_inbound()
    [hangup-handler] -> finish()

Each step below names the extensions.conf line it replaces. The handlers are the
same classes the AGI server used; only the transport underneath changed.
"""

import json
import logging
import re
import time
import unicodedata
from typing import Optional

from sqlalchemy import text

from call_control import channel_limit
from call_control.broadcast_handler import BroadcastCallHandler
from call_control.call_end_handler import CallEndHandler
from call_control.dialstring import trunk_id
from call_control.forward_handler import ForwardCallHandler
from call_control.fs_identity import trunk_endpoint_for_ip
from call_control.fs_vars import dial_status, unanswered_status
from call_control.inbound_handler import InboundCallHandler
from call_control.outbound_handler import OutboundCallHandler
from shared.config import get_settings

logger = logging.getLogger(__name__)

_outbound = OutboundCallHandler()
_inbound = InboundCallHandler()
_forward = ForwardCallHandler()
_call_end = CallEndHandler()
_broadcast = BroadcastCallHandler()

_SOUND_REJECT = "ss-noservice"
_SOUND_ERROR = "an-error-has-occurred"
# Equivalent of Set(JITTERBUFFER(adaptive)=default): adaptive, 60-200 ms.
_JITTERBUFFER = "60:200"
_FORWARD_TIMEOUT = "60"
_SAFE_TOKEN = re.compile(r"[A-Za-z0-9+*#._-]+")
_CONTINUE_ON_FAIL_SET = "_rswitch_continue_on_fail"

# What FreeSWITCH stores per call at hangup (see _publish_cdr / leg_events.sweep_lost_cdrs).
HANGUP_HASH_REALM = "rswitch_cdr"
HANGUP_HASH_VARS = (
    "originate_disposition", "billmsec", "duration", "last_bridge_hangup_cause",
    "last_bridge_proto_specific_hangup_cause", "hangup_cause",
    "rtp_audio_in_media_packet_count", "rtp_audio_out_media_packet_count",
    "rtp_audio_in_skip_packet_count", "rtp_audio_in_quality_percentage",
    # Whether the caller was ever answered: without it an early-media call
    # (originate_disposition SUCCESS on a 183) restores as answered. Keep it last,
    # so entries stored by an older engine still parse field for field.
    "answer_epoch",
)
HANGUP_HASH_FIELDS = "|".join("${" + v + "}" for v in HANGUP_HASH_VARS)


def _sound(name: str) -> str:
    return f"{get_settings().sounds_path.rstrip('/')}/{name}.wav"


def _quoted(value: str) -> str:
    """A value for a {var=...} block that cannot close the block or start a new target.

    Allowlist, not denylist: caller names come from carriers and the PSTN, and
    FreeSWITCH's bridge syntax has many special characters (, | : { } [ ] ^ and
    backslash escapes). Keep letters, digits and combining marks in any script
    (Bengali vowel signs are marks), spaces and + * # . @ ( ) - _.
    """
    cleaned = "".join(c for c in value if _name_char_ok(c))
    return f"'{cleaned}'"


def _name_char_ok(c: str) -> bool:
    return c.isalnum() or c in " +*#.@()-_" or unicodedata.category(c).startswith("M")


def _token(value: str) -> str:
    return value if _SAFE_TOKEN.fullmatch(value) else _quoted(value)


async def _var(conn, name: str) -> str:
    return (await conn.get_variable(name)) or ""


# --- outbound: [from-internal] -------------------------------------------------

async def run_outbound(conn, session) -> None:
    try:
        # AGI(agi://.../route_outbound)
        await _outbound.handle(conn, session)
    except Exception as e:
        # GotoIf($["${AGISTATUS}" != "SUCCESS"]?error)
        logger.error(f"route_outbound failed for {conn.get_unique_id()}: {e}", exc_info=True)
        await _play_error(conn)
        return await finish(conn, session)

    action = await _var(conn, "ROUTE_ACTION")
    if action == "REJECT":
        if await _var(conn, "ROUTE_REJECT_REASON") in ("CHANNEL_LIMIT", "ACCOUNT_CHANNEL_LIMIT",
                                                        "TRUNK_CHANNEL_LIMIT"):
            # Over the account's channel limit: plain 486 Busy, never answered,
            # so the dialer just retries later and nothing is billable.
            await conn.execute("hangup", "USER_BUSY")
        else:
            await _play_reject(conn)
        return await finish(conn, session)

    cli_num = await _var(conn, "ROUTE_CLI_NUM")
    cli_name = await _var(conn, "ROUTE_CLI_NAME")
    timeout = await _var(conn, "ROUTE_DIAL_TIMEOUT")
    await _publish_cdr(conn)
    await _apply_call_cap(conn)
    await _maybe_record(conn)

    if action == "DIAL_INTERNAL":
        # (internal) ... Dial(${ROUTE_DIAL_STRING},${ROUTE_DIAL_TIMEOUT},gT)
        await dial(conn, await _var(conn, "ROUTE_DIAL_STRING"), timeout,
                   trunk_leg=False, cli_num=cli_num, cli_name=cli_name)
        return await finish(conn, session)

    # Set(__CDR_UUID=...) + Dial(${ROUTE_DIAL_STRING},...,gTb(set-jb^s^1))
    status = await dial(conn, await _var(conn, "ROUTE_DIAL_STRING"), timeout,
                        trunk_leg=True, cli_num=cli_num, cli_name=cli_name)
    failover = await _var(conn, "ROUTE_FAILOVER")
    # GotoIf(DIALSTATUS = ANSWER ?done) / GotoIf(ROUTE_FAILOVER = "" ?done).
    # A cancelled caller has no channel left to dial from (Asterisk had already
    # left the dialplan for the hangup handler), so CANCEL ends the call too.
    if status not in ("ANSWER", "CANCEL") and failover:
        logger.info(f"{conn.get_unique_id()}: primary trunk failed ({status}), trying failover")
        _cdr_to_failover_trunk(session, await _var(conn, "CDR_UUID"), failover)
        await _move_trunk_slot(conn, failover)
        await dial(conn, failover, timeout, trunk_leg=True, cli_num=cli_num, cli_name=cli_name)
    await finish(conn, session)


async def _move_trunk_slot(conn, failover: str) -> None:
    """The call counted on its primary trunk (rswitch_trunk_slot, see
    channel_limit.apply_trunk_limit); it now goes out on the failover trunk."""
    slot = await _var(conn, "rswitch_trunk_slot")
    to_tid = trunk_id(failover)
    if not slot.isdecimal() or to_tid is None or int(slot) == to_tid:
        return
    await channel_limit.move_slot(conn, int(slot), to_tid)
    await conn.set_variable("rswitch_trunk_slot", str(to_tid))


def _cdr_to_failover_trunk(session, cdr_uuid: str, failover: str) -> None:
    """The CDR was written with the primary trunk before dialling. Once the call
    goes out through the failover trunk, the CDR must name that trunk: trunk cost
    (rating.py: cdr.outgoing_trunk_id) is priced on it. Asterisk kept the primary
    id, so failover calls were costed at the wrong carrier's rate."""
    tid = trunk_id(failover)
    if session is None or not cdr_uuid or tid is None:
        return
    try:
        session.execute(
            text("UPDATE call_records SET outgoing_trunk_id = :tid WHERE uuid = :uuid"),
            {"tid": tid, "uuid": cdr_uuid},
        )
        session.commit()
    except Exception as e:  # never block the failover dial on a CDR write
        logger.error(f"{cdr_uuid}: could not move CDR to failover trunk {tid}: {e}")


# --- inbound: [from-trunk] -----------------------------------------------------

async def run_inbound(conn, session) -> None:
    # Set(TRUNK_ENDPOINT=${CHANNEL(pjsip,endpoint)}): Asterisk named the endpoint
    # that matched the source IP; FreeSWITCH gives us the IP, so match it here.
    ip = conn.channel_vars.get("variable_sip_network_ip", "")
    endpoint = trunk_endpoint_for_ip(session, ip) if ip else None
    await conn.set_variable("TRUNK_ENDPOINT", endpoint or "")

    try:
        await _inbound.handle(conn, session)
    except Exception as e:
        logger.error(f"route_inbound failed for {conn.get_unique_id()}: {e}", exc_info=True)
        await _play_error(conn)
        return await finish(conn, session)

    if await _var(conn, "ROUTE_ACTION") == "REJECT":
        await _play_reject(conn)
        return await finish(conn, session)

    await _publish_cdr(conn)
    await _apply_call_cap(conn)
    await _maybe_record(conn)
    # Set(JITTERBUFFER(adaptive)=default) on the caller (carrier) leg. As a channel
    # variable, applied when RTP starts: the jitterbuffer app needs a live RTP
    # session, which this leg does not have before the bridge.
    await conn.execute("set", f"jitterbuffer_msec={_JITTERBUFFER}")
    # Dial(${ROUTE_DIAL_STRING},${ROUTE_DIAL_TIMEOUT},gT) -- no b(set-jb) here, so
    # the dialled leg is not a QoS-tracked trunk leg (same as Asterisk).
    # The handler's Set(CALLERID(num|name)) (BD MNP reversed for display) changed
    # the Asterisk channel, so every later Dial presented it. Only a value the
    # handler actually set counts -- otherwise FreeSWITCH passes the caller through.
    cli_num = conn.local_vars.get("CALLERID(num)", "")
    cli_name = conn.local_vars.get("CALLERID(name)", "")
    status = await dial(conn, await _var(conn, "ROUTE_DIAL_STRING"),
                        await _var(conn, "ROUTE_DIAL_TIMEOUT"), trunk_leg=False,
                        cli_num=cli_num, cli_name=cli_name)

    if status != "ANSWER" and await _should_forward(conn, status):
        # (forward) AGI(.../forward_call); swap in the forward's CDR; Dial(...,60,gT)
        await _forward.handle(conn, session)
        forward_cdr = await _var(conn, "FORWARD_CDR_UUID")
        if forward_cdr:
            await conn.set_variable("CDR_UUID", forward_cdr)
            await _publish_cdr(conn)
        forward_dial = await _var(conn, "FORWARD_DIAL_STRING")
        if forward_dial:
            await dial(conn, forward_dial, _FORWARD_TIMEOUT,
                       trunk_leg=trunk_id(forward_dial) is not None,
                       cli_num=cli_num, cli_name=cli_name)
    await finish(conn, session)


async def _should_forward(conn, status: str) -> bool:
    if await _var(conn, "FORWARD_ENABLED") != "1":
        return False
    kind = await _var(conn, "FORWARD_TYPE")
    return (
        (kind == "cfnr" and status == "NOANSWER")
        or (kind == "cfb" and status == "BUSY")
        or (kind == "cfnr_cfb" and status in ("NOANSWER", "BUSY"))
    )


# --- broadcast: [from-broadcast] ------------------------------------------------

async def run_broadcast(conn, session) -> None:
    """An originated broadcast call, answered by the callee.

    The Asterisk .call file carried VOICE_FILE and SURVEY_CONFIG as channel
    variables; JSON cannot go in a FreeSWITCH {...} block, so they are loaded here
    by BROADCAST_ID and the unchanged handler reads them as before.
    """
    from sqlalchemy import text

    broadcast_id = await _var(conn, "BROADCAST_ID")
    row = session.execute(text("""
        SELECT vf.file_path_asterisk AS voice_file, b.survey_config
        FROM broadcasts b JOIN voice_files vf ON b.voice_file_id = vf.id
        WHERE b.id = :id LIMIT 1
    """), {"id": int(broadcast_id) if broadcast_id.isdecimal() else 0}).first()
    if row is not None:
        await conn.set_variable("VOICE_FILE", row.voice_file or "")
        survey = row.survey_config
        if survey is not None and not isinstance(survey, str):
            survey = json.dumps(survey)
        await conn.set_variable("SURVEY_CONFIG", survey or "{}")
    # [from-broadcast]: Answer() / Wait(0.5) / AGI(broadcast_call) / Hangup()
    await conn.execute("answer")
    await conn.execute("sleep", "500")
    try:
        await _broadcast.handle(conn, session)
    finally:
        await conn.execute("hangup")


# --- shared steps --------------------------------------------------------------

async def dial(conn, dial_string: str, timeout, *, trunk_leg: bool,
               cli_num: str = "", cli_name: str = "") -> str:
    """Bridge to dial_string. Sets DIALSTATUS and DIALEDTIME; returns DIALSTATUS."""
    leg_vars = []
    if trunk_leg:
        cdr_uuid = await _var(conn, "CDR_UUID")
        if cdr_uuid:
            # Set(__CDR_UUID=...): the trunk leg's hangup event carries it to leg_events.
            leg_vars.append(f"CDR_UUID={_token(cdr_uuid)}")
        leg_vars.append("rswitch_leg=trunk")
        # b(set-jb^s^1): adaptive jitter buffer on the carrier leg.
        leg_vars.append(f"jitterbuffer_msec={_JITTERBUFFER}")
    if cli_num:
        leg_vars.append(f"origination_caller_id_number={_token(cli_num)}")
        leg_vars.append(f"origination_caller_id_name={_quoted(cli_name or cli_num)}")
    if timeout:
        leg_vars.append(f"leg_timeout={_token(str(timeout))}")
    target = "{" + ",".join(leg_vars) + "}" + dial_string if leg_vars else dial_string

    # Asterisk's Dial() fell through to the next dialplan line on failure;
    # FreeSWITCH hangs the caller up after a failed bridge unless told not to,
    # which would kill failover and CFNR/CFB forwarding.
    if conn.local_vars.get(_CONTINUE_ON_FAIL_SET) != "1":
        await conn.execute("set", "continue_on_fail=true")
        conn.local_vars[_CONTINUE_ON_FAIL_SET] = "1"

    started = time.monotonic()
    done = await conn.execute("bridge", target)
    elapsed = time.monotonic() - started

    status = dial_status(conn.channel_vars.get("variable_originate_disposition", ""))
    if status == "ANSWER" and not _caller_answered(conn, done):
        # 183 early media then a failure: bridged (SUCCESS) but never answered.
        status = unanswered_status(conn.channel_vars)
    await conn.set_variable("DIALSTATUS", status)
    # DIALEDTIME: how long Dial() ran (ring + talk), excluding routing time.
    await conn.set_variable("DIALEDTIME", str(int(elapsed)))
    return status


def _caller_answered(conn, done: dict) -> bool:
    """Was the caller answered by this bridge? (Nothing in these flows answers it
    before bridging.) The CHANNEL_EXECUTE_COMPLETE event carries the live answer
    time (0 = never); answer_epoch only exists once the channel has hung up.
    Unknown -> trust FreeSWITCH's SUCCESS, as before."""
    answered_at = done.get("Caller-Channel-Answered-Time")
    if answered_at is None:
        answered_at = conn.channel_vars.get("variable_answer_epoch")
    if answered_at is None:
        return True
    return answered_at not in ("", "0")


async def finish(conn, session) -> None:
    """Hangup() then [hangup-handler]: finalise the CDR once the channel is gone."""
    # Asterisk's Hangup() reused the failed Dial's cause, so the phone heard why
    # (486 busy, 480 no answer...). Pass the same cause; a plain hangup otherwise.
    await conn.execute("hangup", await _failure_cause(conn))
    await conn.wait_for_hangup()

    if await _var(conn, "DIALSTATUS") == "ANSWER":
        # ANSWEREDTIME: talk time, whole seconds, truncated like Asterisk.
        await conn.set_variable("ANSWEREDTIME", await _var(conn, "CALL_BILLSEC") or "0")
    else:
        await conn.set_variable("ANSWEREDTIME", "")

    # GotoIf($["${CDR_UUID}" = ""]?done)
    if await _var(conn, "CDR_UUID"):
        await _call_end.handle(conn, session)


async def _publish_cdr(conn) -> None:
    """Put CDR_UUID on the caller's channel as a real FreeSWITCH variable.

    The call outlives the engine: if rswitch-api restarts mid-call, FreeSWITCH
    keeps the bridge up, but the flow (and its call_end) is gone. With the CDR id
    on the channel, leg_events can still finalise and bill the call from the
    caller's hangup event. Under Asterisk the CDR id was a channel variable anyway.
    """
    cdr_uuid = await _var(conn, "CDR_UUID")
    if not cdr_uuid or not _SAFE_TOKEN.fullmatch(cdr_uuid):
        return
    await conn.execute("set", f"CDR_UUID={cdr_uuid}")
    await conn.execute("set", "rswitch_leg=caller")
    # FreeSWITCH itself remembers the hangup details (in mod_hash) until the engine
    # has them, so a caller hanging up while the engine is down is still billed.
    # uuid_setvar stores the ${...} unexpanded; FreeSWITCH expands them when the
    # hook runs at the reporting state, after the CDR variables are final.
    await conn.api(f"uuid_setvar {conn.get_unique_id()} api_reporting_hook "
                   f"hash insert/{HANGUP_HASH_REALM}/{cdr_uuid}/{HANGUP_HASH_FIELDS}")


async def _failure_cause(conn) -> str:
    if await _var(conn, "DIALSTATUS") in ("", "ANSWER"):
        return ""
    cause = conn.channel_vars.get("variable_originate_disposition", "")
    return cause if re.fullmatch(r"[A-Z_]{1,40}", cause) and cause != "SUCCESS" else ""


async def _apply_call_cap(conn) -> None:
    """Schedule the call's hangup timer: the lower of the handler's
    CHANNEL(ABSOLUTE_TIMEOUT) (the prepaid credit cap) and the ceiling every call
    gets (settings.max_call_seconds; 0 = none).

    Under AGI, set_variable("CHANNEL(ABSOLUTE_TIMEOUT)", n) set Asterisk's own
    channel timer: hang up n seconds from now. ESL set_variable is local, so the
    timer is scheduled here, once, before the first dial; failover does not
    reset it, exactly as with Asterisk.
    """
    caps = []
    ceiling = get_settings().max_call_seconds
    if ceiling > 0:
        caps.append(ceiling)
    raw = await _var(conn, "CHANNEL(ABSOLUTE_TIMEOUT)")
    if raw.isdecimal() and int(raw) > 0:
        caps.append(int(raw))
    elif raw:
        logger.warning(f"{conn.get_unique_id()}: ignoring unusable ABSOLUTE_TIMEOUT {raw!r}")
    if caps:
        await conn.execute("sched_hangup", f"+{min(caps)} ALLOTTED_TIMEOUT")


async def _maybe_record(conn) -> None:
    # ExecIf(RECORD_CALL = 1 ? MixMonitor(.../${CDR_UUID}.wav,b)) -- 'b': only while bridged.
    if await _var(conn, "RECORD_CALL") != "1":
        return
    cdr_uuid = await _var(conn, "CDR_UUID")
    if not cdr_uuid or not _SAFE_TOKEN.fullmatch(cdr_uuid):
        logger.warning(f"{conn.get_unique_id()}: RECORD_CALL set without a usable CDR_UUID")
        return
    await conn.execute("set", "RECORD_BRIDGE_REQ=true")
    path = f"{get_settings().recording_path.rstrip('/')}/{cdr_uuid}.wav"
    await conn.execute("record_session", path)


async def _play_reject(conn) -> None:
    # (reject) Answer() / Wait(0.5) / Playback(ss-noservice) / Hangup()
    await conn.execute("answer")
    await conn.execute("sleep", "500")
    await conn.execute("playback", _sound(_SOUND_REJECT))


async def _play_error(conn) -> None:
    # (error) Answer() / Playback(an-error-has-occurred) / Hangup()
    await conn.execute("answer")
    await conn.execute("playback", _sound(_SOUND_ERROR))
