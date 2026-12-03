"""
Credit Control Safety Net — Periodic check for active prepaid calls.

Runs every 30 seconds via Celery Beat. For each active call tracked
in Redis, checks:
1. Client balance — can it cover the next 30 seconds?
2. Reseller balance — can the reseller cover the next 30 seconds?

Disconnects over FreeSWITCH ESL (uuid_kill) if either balance is exhausted.

This is a safety net — the primary mechanism is ABSOLUTE_TIMEOUT set by the
outbound handler at call setup time. This task handles edge cases like
concurrent calls draining a shared balance.
"""

import json
import logging
import time

import redis as redis_lib
from celery import shared_task
from sqlalchemy import text

from shared.config import get_settings
from shared.database import get_session
from shared.esl_api import call_uuid, kill_calls

logger = logging.getLogger(__name__)


@shared_task(name="billing.credit_control.check_balances")
def check_active_call_balances():
    """Safety net: check all active prepaid calls and disconnect if balance exhausted."""
    settings = get_settings()
    r = redis_lib.from_url(settings.redis_url)

    # Find all active call keys (SCAN is non-blocking, unlike KEYS)
    keys = list(r.scan_iter(match="rswitch:active_call:*", count=100))
    if not keys:
        return {"checked": 0, "disconnected": 0, "reseller_disconnected": 0}

    disconnected = 0
    reseller_disconnected = 0
    checked = 0
    uuids_to_kill = []

    with get_session() as session:
        for key in keys:
            data = r.get(key)
            if not data:
                continue

            try:
                call = json.loads(data)
            except (json.JSONDecodeError, TypeError):
                r.delete(key)
                continue

            rate_per_minute = call.get("rate_per_minute", 0)
            if rate_per_minute <= 0:
                continue

            checked += 1
            elapsed = time.time() - call["start_time"]
            cost_30s = (30 / 60) * rate_per_minute
            should_disconnect = False
            disconnect_reason = ""

            # ── Check 1: Client balance (prepaid only) ──
            if call.get("billing_type") == "prepaid":
                client_row = session.execute(
                    text("SELECT balance, credit_limit FROM users WHERE id = :uid"),
                    {"uid": call["user_id"]},
                ).first()

                if client_row:
                    client_available = float(client_row.balance or 0) + float(client_row.credit_limit or 0)
                    cost_so_far = (elapsed / 60) * rate_per_minute
                    remaining = client_available - cost_so_far

                    if remaining < cost_30s:
                        should_disconnect = True
                        disconnect_reason = (
                            f"Client {call['user_id']} balance exhausted: "
                            f"remaining={remaining:.4f}, cost_so_far={cost_so_far:.4f}"
                        )

            # ── Check 2: Reseller balance (if parent is reseller + prepaid) ──
            reseller_id = call.get("reseller_id")
            if not should_disconnect and reseller_id:
                reseller_row = session.execute(
                    text("""
                        SELECT balance, credit_limit, billing_type, role
                        FROM users WHERE id = :rid
                    """),
                    {"rid": reseller_id},
                ).first()

                if reseller_row and reseller_row.role == 'reseller' and reseller_row.billing_type == 'prepaid':
                    reseller_available = float(reseller_row.balance or 0) + float(reseller_row.credit_limit or 0)

                    if reseller_available <= 0:
                        should_disconnect = True
                        reseller_disconnected += 1
                        disconnect_reason = (
                            f"Reseller {reseller_id} balance exhausted: "
                            f"available={reseller_available:.4f}"
                        )

            if should_disconnect:
                fs_uuid = call_uuid(call, f"Credit control ({disconnect_reason})")
                if fs_uuid:
                    uuids_to_kill.append(fs_uuid)
                    logger.warning(
                        f"Credit control: {disconnect_reason}, "
                        f"uuid={fs_uuid}, elapsed={elapsed:.0f}s — disconnecting"
                    )
                    disconnected += 1
                r.delete(key)

    # One ESL connection for all hangups
    if uuids_to_kill:
        kill_calls(uuids_to_kill)

    summary = {
        "checked": checked,
        "disconnected": disconnected,
        "reseller_disconnected": reseller_disconnected,
    }
    if disconnected > 0:
        logger.info(f"Credit control: {summary}")
    return summary
