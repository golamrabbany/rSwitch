"""
Pure formatting helpers for voice broadcast — kept dependency-free (stdlib
only) so they unit-test without celery/sqlalchemy/redis, the same way
billing.number_format is.

Two contracts live here:

* build_broadcast_cdr_params — the row a broadcast call inserts into
  call_records. It is a *billable, in_progress* sip_to_trunk CDR carrying
  reseller_id + outgoing_trunk_id and NO inline cost, so the shared
  rating/charging pipeline (billing.tasks.rate_and_charge) rates it exactly
  like a regular outbound call: BD-MSISDN normalize, increment policy, dual
  client+reseller billing, trunk cost. Timestamps are supplied by the caller
  (engine-local datetime.now()), never UTC.

* build_originate_command — the FreeSWITCH `originate` for one number (it
  replaced the Asterisk .call file). It passes the outgoing trunk id and the
  client's reseller id so the call-end handler can populate those CDR columns.
"""
import json
import re


def build_broadcast_cdr_params(
    *,
    uuid,
    user_id,
    sip_account_id,
    reseller_id,
    outgoing_trunk_id,
    broadcast_id,
    caller,
    callee,
    caller_id,
    call_start,
    call_end,
    duration,
):
    """Build the named-bind params for the broadcast CDR INSERT.

    The CDR is intentionally created *unrated* (status='in_progress', no cost
    columns): the shared rater fills total_cost / reseller_cost / trunk_cost /
    matched_prefix / billable_duration. billsec drives the rating and, for a
    post-answer broadcast leg, equals the answered playback duration.
    """
    return {
        "uuid": uuid,
        "user_id": user_id,
        "sip_account_id": sip_account_id,
        "reseller_id": reseller_id,
        "outgoing_trunk_id": outgoing_trunk_id,
        "broadcast_id": broadcast_id,
        "caller": caller,
        "callee": callee,
        "caller_id": caller_id,
        "call_start": call_start,
        "call_end": call_end,
        "duration": duration,
        "billsec": duration,
        "call_flow": "sip_to_trunk",
        "call_type": "broadcast",
        "disposition": "ANSWERED",
        "status": "in_progress",
    }


_SAFE_VALUE = re.compile(r"[A-Za-z0-9+_.-]{1,64}")


def build_originate_command(
    number,
    broadcast,
    dial_string,
    *,
    outgoing_trunk_id,
    reseller_id,
    engine_esl_addr,
):
    """The FreeSWITCH `originate` for one broadcast number (was the Asterisk .call file).

    The answered leg runs `socket <engine> async full` with rswitch_script=broadcast_call,
    so the engine's BroadcastCallHandler takes it. Only ids and plain values go on the
    channel; the voice file and survey JSON are loaded by flows.run_broadcast.
    reseller_id renders empty when the client has no reseller (handler reads NULL).
    """
    from call_control.dialstring import UnsafeDialTarget

    values = [
        ("rswitch_script", "broadcast_call"),
        ("BROADCAST_ID", broadcast.id),
        ("BROADCAST_NUMBER_ID", number.id),
        ("BROADCAST_TYPE", broadcast.type),
        ("BROADCAST_CALLEE", number.phone_number),
        ("RSWITCH_USER_ID", broadcast.user_id),
        ("RSWITCH_SIP_ACCOUNT_ID", broadcast.sip_account_id),
        ("RSWITCH_OUTGOING_TRUNK_ID", outgoing_trunk_id),
        ("RSWITCH_RESELLER_ID", "" if reseller_id is None else reseller_id),
        # Asterisk .call: WaitTime / MaxRetries / RetryTime
        ("originate_timeout", broadcast.ring_timeout or 30),
        ("originate_retries", (broadcast.retry_attempts or 0) + 1),  # total tries; .call MaxRetries was extra tries
        ("originate_retry_sleep_ms", (broadcast.retry_delay or 60) * 1000),
        ("origination_caller_id_number", broadcast.caller_id_number or "0000"),
    ]
    parts = []
    for key, value in values:
        text_value = "" if value is None else str(value)
        if text_value and not _SAFE_VALUE.fullmatch(text_value):
            raise UnsafeDialTarget(f"refusing to originate with {key}={text_value!r}")
        parts.append(f"{key}={text_value}")
    return "originate {" + ",".join(parts) + "}" + f"{dial_string} &socket({engine_esl_addr} async full)"
