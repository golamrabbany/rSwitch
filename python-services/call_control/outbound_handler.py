"""
Outbound Call Handler — Port of app/Services/Agi/OutboundCallHandler.php

Handles SIP-to-Trunk and SIP-to-SIP call routing.
Called from extensions.conf [from-internal] context via FastAGI.

Flow:
1. Extract SIP account from channel name
2. Validate account and user (active, not suspended)
3. Check destination against blacklist/whitelist
4. Look up rate and validate balance
5. Check daily limits
6. Detect internal calls (SIP-to-SIP)
7. Select trunk with RouteSelectionService
8. Apply dial manipulation (prefix add/remove)
9. Set CLI (Caller ID)
10. Create CDR record
11. Set channel variables for dialplan
"""

import json
import logging
import os
import random
import re
import time
import uuid
from datetime import datetime, time as dt_time, timedelta, timezone
from decimal import Decimal
from typing import Optional
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

import redis as redis_lib
from sqlalchemy import bindparam, text, func
from sqlalchemy.orm import Session

from call_control import channel_limit
from call_control.connection import CallConnection
from call_control.dialstring import sip_user, trunk
from billing.cost_basis import affordable_seconds
from billing.number_format import (
    normalize_bd_msisdn,
    apply_bd_mnp,
    is_malformed_bd_mobile,
)

logger = logging.getLogger(__name__)

# Module-level Redis connection pool — reused across all calls (no TCP per call)
_redis_pool = None


def _needs_ip_check(auth_type: str) -> bool:
    return auth_type in ("ip", "both")


def _ip_allowed(src_ip: str, allowed_ips) -> bool:
    """True when src_ip is one of the comma-separated allowed_ips."""
    if not src_ip or not allowed_ips:
        return False
    return src_ip in {ip.strip() for ip in str(allowed_ips).split(",") if ip.strip()}


def _weighted_select(routes):
    """Select a route using weighted random among the best candidates.
    Routes are already sorted by prefix length DESC, priority ASC, weight DESC.
    Candidates share the longest matching prefix AND its best (lowest) priority;
    weight is the probability among them. A shorter prefix never joins the pool:
    a generic '880' route must not take calls a specific '88017' route covers
    (it is still a failover candidate, see `remaining` in the handler)."""
    import random

    if len(routes) == 1:
        return routes[0]

    # Longest prefix, then its best priority (already sorted)
    best_len = len(routes[0].prefix)
    best_priority = routes[0].priority

    candidates = [r for r in routes
                  if len(r.prefix) == best_len and r.priority == best_priority]

    if len(candidates) == 1:
        return candidates[0]

    # Weighted random selection
    weights = [max(r.weight or 1, 1) for r in candidates]
    return random.choices(candidates, weights=weights, k=1)[0]


_DAY_NAMES = ("mon", "tue", "wed", "thu", "fri", "sat", "sun")


def _seconds_of_day(value) -> Optional[int]:
    """A MySQL TIME (timedelta), datetime.time or 'HH:MM[:SS]' string -> seconds."""
    if value is None or value == "":
        return None
    if isinstance(value, timedelta):
        return int(value.total_seconds()) % 86400
    if isinstance(value, dt_time):
        return value.hour * 3600 + value.minute * 60 + value.second
    parts = [int(p) for p in str(value).split(":")]
    parts += [0] * (3 - len(parts))
    return parts[0] * 3600 + parts[1] * 60 + parts[2]


def route_active_at(route, at: datetime) -> bool:
    """Whether a trunk route's time restrictions allow it at ``at`` (aware).

    Same rules as the admin preview (RouteSelectionService::matchesTimeWindow):
    evaluated in the route's timezone (UTC when empty or unknown); days_of_week
    ('mon,tue,...') applies on its own; time_start..time_end is [start, end),
    and an end before the start is an overnight window. A missing start means
    midnight, a missing end the end of the day.
    """
    zone = timezone.utc
    if getattr(route, "timezone", None):
        try:
            zone = ZoneInfo(route.timezone)
        except (ZoneInfoNotFoundError, ValueError):
            logger.warning(f"route {getattr(route, 'id', '?')}: unknown timezone "
                           f"{route.timezone!r}, using UTC")
    local = at.astimezone(zone)

    days = getattr(route, "days_of_week", None)
    if days:
        allowed = {d.strip().lower() for d in str(days).split(",") if d.strip()}
        if _DAY_NAMES[local.weekday()] not in allowed:
            return False

    start = _seconds_of_day(getattr(route, "time_start", None))
    end = _seconds_of_day(getattr(route, "time_end", None))
    if start is None and end is None:
        return True
    start = 0 if start is None else start
    end = 86400 if end is None else end
    now = local.hour * 3600 + local.minute * 60 + local.second
    if start <= end:
        return start <= now < end
    return now >= start or now < end


def active_routes(routes, at: datetime):
    """The routes whose time restrictions allow them at ``at``, order kept."""
    return [r for r in routes if route_active_at(r, at)]


def cli_owner_can_pay(owner, rate_row) -> bool:
    """Whether a random-CLI pool number's owner passes the call's admission rules.

    The owner is the billed party, so it faces the same gates the call will:
    a rate for the destination (else CLIENT_NO_RATE), and for prepaid owners
    min_balance_for_calls plus the first billable block (affordable_seconds).
    Skipping an owner here lets the next pool number be tried instead.
    """
    if rate_row is None:
        return False
    if owner.billing_type != "prepaid":
        return True
    available = Decimal(str(owner.balance or 0)) + Decimal(str(owner.credit_limit or 0))
    if available < Decimal(str(owner.min_balance_for_calls or 0)):
        return False
    per_minute = Decimal(str(rate_row.rate_per_minute or 0))
    if per_minute <= 0:
        return True
    return affordable_seconds(available, per_minute, rate_row.min_duration,
                              rate_row.billing_increment, rate_row.connection_fee) > 0


def _get_redis() -> redis_lib.Redis:
    """Get Redis client from shared connection pool (created once, reused)."""
    global _redis_pool
    if _redis_pool is None:
        from shared.config import get_settings
        redis_url = get_settings().redis_url
        _redis_pool = redis_lib.ConnectionPool.from_url(redis_url, max_connections=20)
    return redis_lib.Redis(connection_pool=_redis_pool)



_SIP_USER = re.compile(r"[A-Za-z0-9_.+-]{1,64}")


async def callee_registered(conn, extension: str) -> bool:
    """True if the SIP account `extension` has a live registration on the phone
    profile. FreeSWITCH's `sofia_contact` replies with the contact, or with
    error/user_not_registered (Asterisk kept this in ps_contacts)."""
    if not _SIP_USER.fullmatch(extension or ""):
        return False
    from shared.config import get_settings
    reply = await conn.api(f"sofia_contact internal/{extension}@{get_settings().fs_domain}")
    reply = (reply or "").strip()
    return bool(reply) and not reply.startswith("error/")

# Random CLI pool ids per reseller, refreshed once a minute. The whole pick used to be
# one `ORDER BY RAND()` over every user of the reseller on every call: a full scan and
# filesort (~30-70 ms with 2000 accounts on RG) that blocked the engine's event loop.
_CLI_POOL_TTL = 60.0
_CLI_POOL_SAMPLE = 50
_cli_pool_cache: dict[int, tuple[float, list[int]]] = {}

_CLI_POOL_IDS = text("""
    SELECT s.id FROM sip_accounts s JOIN users u ON u.id = s.user_id
    WHERE u.parent_id = :rid AND s.status = 'active' AND u.status = 'active'
      AND s.caller_id_number IS NOT NULL AND s.caller_id_number <> ''
    UNION
    SELECT s.id FROM sip_accounts s JOIN users u ON u.id = s.user_id
    WHERE u.id = :rid AND s.status = 'active' AND u.status = 'active'
      AND s.caller_id_number IS NOT NULL AND s.caller_id_number <> ''
""")

_CLI_CANDIDATES = text("""
    SELECT s.id AS sip_id, s.caller_id_number,
           u.id AS uid, u.parent_id, u.balance, u.credit_limit,
           u.billing_type, u.rate_group_id, u.min_balance_for_calls,
           u.destination_whitelist_enabled,
           u.daily_call_limit, u.daily_spend_limit
    FROM sip_accounts s
    JOIN users u ON u.id = s.user_id
    WHERE s.id IN :ids
      AND s.status = 'active' AND u.status = 'active'
      AND s.caller_id_number IS NOT NULL AND s.caller_id_number <> ''
""").bindparams(bindparam("ids", expanding=True))


def random_cli_candidates(session: Session, reseller_id: int, self_sip_id: int) -> list:
    """Up to 50 numbers of the reseller's pool (its clients' and its own), in random
    order, never the calling account. Status and balances are read fresh for the
    sampled rows (by primary key); only the list of pool ids is cached."""
    now = time.monotonic()
    hit = _cli_pool_cache.get(reseller_id)
    if hit is None or now - hit[0] >= _CLI_POOL_TTL:
        ids = [r[0] for r in session.execute(_CLI_POOL_IDS, {"rid": reseller_id})]
        hit = (now, ids)
        _cli_pool_cache[reseller_id] = hit
    pool = [i for i in hit[1] if i != self_sip_id]
    picked = random.sample(pool, min(_CLI_POOL_SAMPLE, len(pool)))
    if not picked:
        return []
    rows = {r.sip_id: r for r in session.execute(_CLI_CANDIDATES, {"ids": picked})}
    return [rows[i] for i in picked if i in rows]


class OutboundCallHandler:
    """Handles outbound call routing decisions via AGI."""

    async def handle(self, agi: CallConnection, session: Session) -> None:
        try:
            await self._process(agi, session)
        except Exception as e:
            logger.error(f"Outbound handler error: {e}", exc_info=True)
            await agi.set_variable("ROUTE_ACTION", "REJECT")
            await agi.set_variable("ROUTE_REJECT_REASON", "internal_error")

        # If the call was rejected, the dialplan will Answer() + Playback() the
        # prompt — which makes Active Calls show it as 'Answered'. Tell the AMI
        # listener to drop it from the live list so the UI is honest.
        if agi.route_action == "REJECT":
            try:
                from monitoring.fs_monitor import get_monitor
                await get_monitor().mark_call_rejected(agi.get_unique_id())
            except Exception as e:
                logger.debug(f"mark_call_rejected failed: {e}")

    async def _reject(self, agi: CallConnection, session: Session, reason: str, *,
                      caller: str = "", callee: str = "", src_ip: str = "",
                      user_agent: str = "", sip_id=None, user_id=None,
                      reseller_id=None) -> None:
        """Reject the call AND record it as a FAILED CDR so the rejection is
        auditable (hangup_cause = reason, e.g. NO_BALANCE, CLIENT_NO_RATE).

        Without this, pre-dial rejections leave no CDR and you cannot answer
        "why did this call fail?". Never raises — a logging failure must not
        change the admission decision. Skips the CDR when there is no user to
        attribute it to (e.g. unknown SIP account)."""
        if user_id is not None:
            try:
                session.execute(
                    text("""
                        INSERT INTO call_records
                        (uuid, sip_account_id, user_id, reseller_id, call_flow,
                         caller, callee, destination, src_ip, user_agent,
                         call_start, call_end, duration, billsec,
                         disposition, hangup_cause, status, created_at)
                        VALUES
                        (:uuid, :sip_id, :user_id, :reseller_id, 'sip_to_trunk',
                         :caller, :callee, :callee, :src_ip, :user_agent,
                         NOW(), NOW(), 0, 0,
                         'FAILED', :reason, 'unbillable', NOW())
                    """),
                    {
                        "uuid": str(uuid.uuid4()),
                        "sip_id": sip_id,
                        "user_id": user_id,
                        "reseller_id": reseller_id,
                        "caller": (caller or "")[:40],
                        "callee": (callee or "")[:40],
                        "src_ip": (src_ip or "")[:45],
                        "user_agent": (user_agent or "")[:255],
                        "reason": reason,
                    },
                )
                session.commit()
            except Exception as e:
                logger.error(f"_reject: CDR insert failed ({reason}): {e}")
                try:
                    session.rollback()
                except Exception:
                    pass
        await agi.set_variable("ROUTE_ACTION", "REJECT")
        await agi.set_variable("ROUTE_REJECT_REASON", reason)

    async def _process(self, agi: CallConnection, session: Session) -> None:
        channel = agi.get_channel()
        extension = agi.get_extension()
        caller_id = agi.get_caller_id()

        # Get SIP device info
        src_ip_raw = await agi.get_variable("CHANNEL(pjsip,remote_addr)") or ""
        src_ip = src_ip_raw.split(":")[0] if src_ip_raw else ""  # Strip port
        user_agent = await agi.get_variable("PJSIP_HEADER(read,User-Agent)") or ""

        await agi.verbose(f"rSwitch: Outbound {caller_id} -> {extension} (IP:{src_ip})")

        # 1. Which SIP account placed the call (the switch's auth identity:
        # FreeSWITCH digest user / ACL token, or the PJSIP channel name on Asterisk).
        username = agi.get_sip_username()
        if not username:
            await agi.verbose("rSwitch: Cannot extract SIP account from channel")
            await agi.set_variable("ROUTE_ACTION", "REJECT")
            return

        # 2. Look up SIP account and user
        row = session.execute(
            text("""
                SELECT s.id, s.user_id, s.username, s.caller_id_name, s.caller_id_number,
                       s.random_caller_id, s.max_channels, s.allow_p2p, s.allow_recording,
                       s.status as sip_status, s.auth_type, s.allowed_ips,
                       u.id as uid, u.name, u.role, u.parent_id, u.status as user_status,
                       u.billing_type, u.balance, u.credit_limit, u.rate_group_id,
                       u.min_balance_for_calls, u.daily_spend_limit, u.daily_call_limit,
                       u.destination_whitelist_enabled, u.max_channels as account_max_channels
                FROM sip_accounts s
                JOIN users u ON s.user_id = u.id
                WHERE s.username = :username
                LIMIT 1
            """),
            {"username": username},
        ).first()

        if not row:
            await agi.verbose(f"rSwitch: SIP account {username} not found")
            await agi.set_variable("ROUTE_ACTION", "REJECT")
            return

        if row.sip_status != "active" or row.user_status != "active":
            await agi.verbose(f"rSwitch: Account/user suspended")
            await self._reject(agi, session, "ACCOUNT_SUSPENDED",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            return

        # 2a. Source IP for "ip" and "both" accounts. Asterisk enforced it itself
        # (identify_by=ip); FreeSWITCH checks "both" by password only, and "ip"
        # via the sip_ips ACL -- re-checked here as a second layer.
        if _needs_ip_check(row.auth_type) and not _ip_allowed(src_ip, row.allowed_ips):
            await agi.verbose(f"rSwitch: {username} called from {src_ip}, not in allowed_ips")
            await self._reject(agi, session, "IP_NOT_ALLOWED",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            return

        # 2c. Concurrent call limit of the ORIGINATING SIP account (max_channels).
        # Counted in FreeSWITCH (mod_hash); see call_control/channel_limit.py.
        if not await channel_limit.admit(agi, row.id, username, row.max_channels,
                                         channel_limit.get_mode(session)):
            await self._reject(agi, session, "CHANNEL_LIMIT",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            return

        # 2d. Concurrent call limit of the CLIENT ACCOUNT that owns that SIP
        # account: all of its SIP accounts together (users.max_channels).
        if not await channel_limit.admit(agi, row.uid, str(row.uid), row.account_max_channels,
                                         channel_limit.get_mode(session, key=channel_limit.ACCOUNT_SETTING),
                                         realm=channel_limit.ACCOUNT_REALM, kind="account"):
            # Refused before dialling: give the SIP account its slot back too.
            await channel_limit.release(agi, channel_limit.REALM, row.id)
            await self._reject(agi, session, "ACCOUNT_CHANNEL_LIMIT",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            return

        # 2b. Resolve billing identity.
        # Default: the originating account is the billed party.
        # Random CLI policy: the call is presented with — and billed to the owner
        # of — a random number from the reseller's pool. Re-pick if that owner
        # cannot afford the call; reject only if no pool member can.
        bill_uid = row.uid
        bill_parent_id = row.parent_id
        bill_balance = row.balance
        bill_credit_limit = row.credit_limit
        bill_billing_type = row.billing_type
        bill_rate_group_id = row.rate_group_id
        bill_min_balance = row.min_balance_for_calls
        bill_whitelist = row.destination_whitelist_enabled
        bill_daily_call_limit = row.daily_call_limit
        bill_daily_spend_limit = row.daily_spend_limit
        bill_sip_id = row.id
        random_cli_num = None

        if row.random_caller_id:
            candidates = random_cli_candidates(session, row.parent_id, row.id)

            chosen = None
            # Rates are stored in 880 form: look up with the normalized number,
            # as the client rate gate below does (the raw 017... found no rate,
            # which silently skipped this check).
            cand_dest = normalize_bd_msisdn(extension)
            for cand in candidates:
                rate_chk = None
                if cand.rate_group_id:
                    rate_chk = session.execute(
                        text("""
                            SELECT rate_per_minute, min_duration, billing_increment, connection_fee
                            FROM rates
                            WHERE rate_group_id = :rg AND status = 'active'
                              AND effective_date <= CURDATE()
                              AND (end_date IS NULL OR end_date > CURDATE())
                              AND :dest LIKE CONCAT(prefix, '%')
                            ORDER BY LENGTH(prefix) DESC LIMIT 1
                        """),
                        {"rg": cand.rate_group_id, "dest": cand_dest},
                    ).first()
                # The owner is billed: it must pass the call's own admission rules.
                if not cli_owner_can_pay(cand, rate_chk):
                    continue
                chosen = cand
                break

            if not chosen:
                await agi.verbose("rSwitch: Random CLI — no affordable number in reseller pool")
                await self._reject(agi, session, "NO_BALANCE",
                                   caller=caller_id, callee=extension, src_ip=src_ip,
                                   user_agent=user_agent, sip_id=row.id,
                                   user_id=row.uid, reseller_id=row.parent_id)
                return

            bill_uid = chosen.uid
            bill_parent_id = chosen.parent_id
            bill_balance = chosen.balance
            bill_credit_limit = chosen.credit_limit
            bill_billing_type = chosen.billing_type
            bill_rate_group_id = chosen.rate_group_id
            bill_min_balance = chosen.min_balance_for_calls
            bill_whitelist = chosen.destination_whitelist_enabled
            bill_daily_call_limit = chosen.daily_call_limit
            bill_daily_spend_limit = chosen.daily_spend_limit
            bill_sip_id = chosen.sip_id
            random_cli_num = chosen.caller_id_number
            await agi.verbose(f"rSwitch: Random CLI {random_cli_num} billed to user {bill_uid}")
            # Publish the presented CLI keyed by the channel uniqueid so
            # the live-calls feed can show the random CLI (per policy) instead
            # of the originating device. Short TTL — only needed during the call.
            try:
                _ast_uid = await agi.get_variable("CHANNEL(uniqueid)")
                if _ast_uid:
                    _get_redis().setex(f"rswitch:cli_map:{_ast_uid}", 7200, str(random_cli_num))
            except Exception as _e:
                logger.warning(f"rSwitch: cli_map publish failed: {_e}")

        # 3. Check destination whitelist/blacklist
        if bill_whitelist:
            allowed = session.execute(
                text("""
                    SELECT 1 FROM destination_list_entries e
                    JOIN destination_lists d ON e.destination_list_id = d.id
                    WHERE d.user_id = :user_id AND d.type = 'whitelist'
                    AND :dest LIKE CONCAT(e.prefix, '%')
                    LIMIT 1
                """),
                {"user_id": bill_uid, "dest": extension},
            ).first()
            if not allowed:
                await agi.verbose("rSwitch: Destination not in whitelist")
                await self._reject(agi, session, "DEST_NOT_WHITELISTED",
                                   caller=caller_id, callee=extension, src_ip=src_ip,
                                   user_agent=user_agent, sip_id=row.id,
                                   user_id=row.uid, reseller_id=row.parent_id)
                return

        # 4. Rate lookup and balance check (against the billed party)
        if bill_rate_group_id and bill_billing_type == "prepaid":
            balance = Decimal(str(bill_balance or 0))
            credit_limit = Decimal(str(bill_credit_limit or 0))
            min_balance = Decimal(str(bill_min_balance or 0))
            available = balance + credit_limit

            if available < min_balance:
                await agi.verbose(f"rSwitch: Insufficient balance ({available})")
                await self._reject(agi, session, "NO_BALANCE",
                                   caller=caller_id, callee=extension, src_ip=src_ip,
                                   user_agent=user_agent, sip_id=row.id,
                                   user_id=row.uid, reseller_id=row.parent_id)
                return

        # 4a. Reseller blocked check (Redis flag — instant, no DB query)
        if bill_parent_id:
            try:
                r = _get_redis()
                if r.exists(f"rswitch:reseller_blocked:{bill_parent_id}"):
                    await agi.verbose(f"rSwitch: Reseller {bill_parent_id} is blocked (insufficient balance)")
                    await self._reject(agi, session, "RESELLER_BLOCKED",
                                       caller=caller_id, callee=extension, src_ip=src_ip,
                                       user_agent=user_agent, sip_id=row.id,
                                       user_id=row.uid, reseller_id=row.parent_id)
                    return
            except Exception as e:
                logger.warning(f"rSwitch: Redis check failed for reseller block: {e}")

        # 4b. Reseller rate_group + balance check (for clients under resellers)
        if bill_parent_id:
            reseller = session.execute(
                text("""
                    SELECT id, role, balance, credit_limit, billing_type, rate_group_id
                    FROM users WHERE id = :pid LIMIT 1
                """),
                {"pid": bill_parent_id},
            ).first()

            # Only check if parent is a reseller (not super_admin)
            if reseller and reseller.role == 'reseller':
                _rj = dict(caller=caller_id, callee=extension, src_ip=src_ip,
                           user_agent=user_agent, sip_id=row.id, user_id=row.uid,
                           reseller_id=row.parent_id)
                # CHECK 1: Reseller MUST have a rate_group — billing is incomplete without it
                if not reseller.rate_group_id:
                    await agi.verbose(f"rSwitch: Reseller {reseller.id} has no rate_group — call blocked")
                    await self._reject(agi, session, "RESELLER_NO_RATEGROUP", **_rj)
                    return

                # CHECK 1b: Reseller must have a MATCHING rate for the destination —
                # else the platform can't bill the reseller (revenue leak). Reject.
                # Only the TRUNK rate is allowed to be missing (-> trunk_cost 0).
                # Uses the same normalized destination as rating (01... -> 880...).
                reseller_rate = session.execute(
                    text("""
                        SELECT 1 FROM rates
                        WHERE rate_group_id = :rg AND status = 'active'
                        AND effective_date <= CURDATE()
                        AND (end_date IS NULL OR end_date > CURDATE())
                        AND :dest LIKE CONCAT(prefix, '%')
                        LIMIT 1
                    """),
                    {"rg": reseller.rate_group_id, "dest": normalize_bd_msisdn(extension)},
                ).first()
                if not reseller_rate:
                    await agi.verbose(f"rSwitch: No reseller rate for {extension} — call blocked")
                    await self._reject(agi, session, "RESELLER_NO_RATE", **_rj)
                    return

                # CHECK 2: Reseller must have sufficient balance (prepaid only)
                if reseller.billing_type == 'prepaid':
                    reseller_balance = Decimal(str(reseller.balance or 0))
                    reseller_credit = Decimal(str(reseller.credit_limit or 0))
                    reseller_available = reseller_balance + reseller_credit

                    if reseller_available <= Decimal("0"):
                        await agi.verbose(f"rSwitch: Reseller insufficient balance ({reseller_available})")
                        await self._reject(agi, session, "RESELLER_NO_BALANCE", **_rj)
                        return

        # 4b2. Client rate validation (admission gate). The call MUST be billable
        # to the client. Uses the SAME normalized destination as rating
        # (callee 01XXXXXXXXX -> 8801XXXXXXXXX), so it rejects exactly the calls
        # rating would mark unbillable — no silent free calls. A missing TRUNK
        # rate is allowed (trunk_cost just becomes 0, client+reseller still
        # billed from their own rates); only the client/reseller rates gate.
        billing_dest = normalize_bd_msisdn(extension)
        client_rate_row = None
        if bill_rate_group_id:
            client_rate_row = session.execute(
                text("""
                    SELECT rate_per_minute, min_duration, billing_increment, connection_fee
                    FROM rates
                    WHERE rate_group_id = :rg_id
                    AND status = 'active'
                    AND effective_date <= CURDATE()
                    AND (end_date IS NULL OR end_date > CURDATE())
                    AND :dest LIKE CONCAT(prefix, '%')
                    ORDER BY LENGTH(prefix) DESC
                    LIMIT 1
                """),
                {"rg_id": bill_rate_group_id, "dest": billing_dest},
            ).first()

        if not client_rate_row:
            await agi.verbose(f"rSwitch: No client rate for {billing_dest} — call blocked")
            await self._reject(agi, session, "CLIENT_NO_RATE",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            return

        rate_per_minute = Decimal(str(client_rate_row.rate_per_minute))

        # 4c. Credit control: a prepaid call may last only as long as the balance
        # pays for, under the rate's increment policy and connection fee
        # (billing.cost_basis.affordable_seconds). Not even the first block
        # affordable -> refused. The old cap was max(60, balance / rate): a zero
        # balance talked for a free minute.
        if bill_billing_type == "prepaid" and rate_per_minute > 0:
            available_balance = Decimal(str(bill_balance or 0)) + Decimal(str(bill_credit_limit or 0))
            max_seconds = affordable_seconds(
                available_balance, rate_per_minute,
                client_rate_row.min_duration, client_rate_row.billing_increment,
                client_rate_row.connection_fee,
            )
            if max_seconds <= 0:
                await agi.verbose(
                    f"rSwitch: balance {available_balance} does not cover the first "
                    f"billable block at {rate_per_minute}/min — call blocked")
                await self._reject(agi, session, "NO_BALANCE",
                                   caller=caller_id, callee=extension, src_ip=src_ip,
                                   user_agent=user_agent, sip_id=row.id,
                                   user_id=row.uid, reseller_id=row.parent_id)
                return
            await agi.set_variable("RSWITCH_MAX_DURATION", str(max_seconds))
            await agi.verbose(f"rSwitch: Credit control max_duration={max_seconds}s")

        # 5. Check daily limits (against the billed party)
        if bill_daily_call_limit or bill_daily_spend_limit:
            today_start = datetime.now().replace(hour=0, minute=0, second=0)
            stats = session.execute(
                text("""
                    SELECT COUNT(*) as call_count, COALESCE(SUM(total_cost), 0) as total_spend
                    FROM call_records
                    WHERE user_id = :user_id AND call_start >= :today
                """),
                {"user_id": bill_uid, "today": today_start},
            ).first()

            _rjd = dict(caller=caller_id, callee=extension, src_ip=src_ip,
                        user_agent=user_agent, sip_id=row.id, user_id=row.uid,
                        reseller_id=row.parent_id)
            if bill_daily_call_limit and stats.call_count >= bill_daily_call_limit:
                await agi.verbose("rSwitch: Daily call limit reached")
                await self._reject(agi, session, "DAILY_CALL_LIMIT", **_rjd)
                return

            if bill_daily_spend_limit and Decimal(str(stats.total_spend)) >= Decimal(str(bill_daily_spend_limit)):
                await agi.verbose("rSwitch: Daily spend limit reached")
                await self._reject(agi, session, "DAILY_SPEND_LIMIT", **_rjd)
                return

        # 6. Check for internal SIP-to-SIP call
        internal_target = session.execute(
            text("""
                SELECT s.id, s.username, s.user_id FROM sip_accounts s
                WHERE s.username = :ext AND s.status = 'active'
                LIMIT 1
            """),
            {"ext": extension},
        ).first()

        if internal_target:
            if not row.allow_p2p:
                await agi.verbose("rSwitch: P2P calls not allowed for this account")
                await self._reject(agi, session, "P2P_NOT_ALLOWED",
                                   caller=caller_id, callee=extension, src_ip=src_ip,
                                   user_agent=user_agent, sip_id=row.id,
                                   user_id=row.uid, reseller_id=row.parent_id)
                return

            # Is the callee registered right now? (FreeSWITCH's live contact)
            contact = await callee_registered(agi, extension)

            # Create CDR regardless of registration status
            cdr_uuid = str(uuid.uuid4())

            if contact:
                # Callee is registered — normal P2P call
                session.execute(
                    text("""
                        INSERT INTO call_records
                        (uuid, sip_account_id, user_id, reseller_id, call_flow,
                         caller, callee, src_ip, user_agent,
                         call_start, disposition, status, created_at)
                        VALUES
                        (:uuid, :sip_id, :user_id, :reseller_id, 'sip_to_sip',
                         :caller, :callee, :src_ip, :user_agent,
                         NOW(), 'ANSWERED', 'in_progress', NOW())
                    """),
                    {
                        "uuid": cdr_uuid,
                        "sip_id": row.id,
                        "user_id": row.uid,
                        "reseller_id": row.parent_id,
                        "caller": caller_id,
                        "callee": extension,
                        "src_ip": src_ip,
                        "user_agent": user_agent,
                    },
                )
                session.commit()

                await agi.set_variable("ROUTE_ACTION", "DIAL_INTERNAL")
                await agi.set_variable("ROUTE_DIAL_STRING", sip_user(extension))
                await agi.set_variable("ROUTE_DIAL_TIMEOUT", "60")
                await agi.set_variable("ROUTE_CLI_NAME", row.caller_id_name or username)
                await agi.set_variable("ROUTE_CLI_NUM", row.caller_id_number or caller_id)
                await agi.set_variable("CDR_UUID", cdr_uuid)
                await agi.set_variable("RECORD_CALL", "1" if row.allow_recording else "0")
                await agi.verbose(f"rSwitch: Internal call to {extension}")
            else:
                # Callee NOT registered — play wrong_number, CDR with FAILED
                session.execute(
                    text("""
                        INSERT INTO call_records
                        (uuid, sip_account_id, user_id, reseller_id, call_flow,
                         caller, callee, src_ip, user_agent,
                         call_start, call_end, duration, billsec,
                         disposition, hangup_cause, status, created_at)
                        VALUES
                        (:uuid, :sip_id, :user_id, :reseller_id, 'sip_to_sip',
                         :caller, :callee, :src_ip, :user_agent,
                         NOW(), NOW(), 0, 0,
                         'FAILED', 'CALLEE_NOT_REGISTERED', 'unbillable', NOW())
                    """),
                    {
                        "uuid": cdr_uuid,
                        "sip_id": row.id,
                        "user_id": row.uid,
                        "reseller_id": row.parent_id,
                        "caller": caller_id,
                        "callee": extension,
                        "src_ip": src_ip,
                        "user_agent": user_agent,
                    },
                )
                session.commit()

                await agi.set_variable("CDR_UUID", cdr_uuid)

                # Play announcement directly from AGI
                await agi.answer()
                await agi.exec("Wait", "0.5")
                await agi.exec("Playback", "IVR/wrong_number")
                await agi.set_variable("ROUTE_ACTION", "REJECT")
                await agi.verbose(f"rSwitch: {extension} not registered — played wrong_number")

            return

        # 7. Select trunk via route selection
        routes = session.execute(
            text("""
                SELECT tr.id, tr.prefix, tr.priority, tr.weight, tr.trunk_id,
                       tr.remove_prefix, tr.add_prefix, t.tech_prefix,
                       tr.mnp_enabled,
                       tr.time_start, tr.time_end, tr.days_of_week, tr.timezone,
                       t.name as trunk_name, t.id as tid, t.direction as trunk_direction,
                       t.cli_mode, t.cli_override_number, t.max_channels as trunk_max_channels
                FROM trunk_routes tr
                JOIN trunks t ON tr.trunk_id = t.id
                WHERE tr.status = 'active'
                AND t.status = 'active'
                AND t.direction IN ('outgoing', 'both')
                AND :dest LIKE CONCAT(tr.prefix, '%')
                ORDER BY LENGTH(tr.prefix) DESC, tr.priority ASC, tr.weight DESC
            """),
            {"dest": extension},
        ).fetchall()
        # Time-restricted routes (office hours, weekdays...) only while allowed.
        routes = active_routes(routes, datetime.now(timezone.utc))

        if not routes:
            # No trunk route — create CDR with FAILED and play wrong_number
            cdr_uuid = str(uuid.uuid4())
            session.execute(
                text("""
                    INSERT INTO call_records
                    (uuid, sip_account_id, user_id, reseller_id, call_flow,
                     caller, callee, destination, src_ip, user_agent,
                     call_start, call_end, duration, billsec,
                     disposition, hangup_cause, status, created_at)
                    VALUES
                    (:uuid, :sip_id, :user_id, :reseller_id, 'sip_to_trunk',
                     :caller, :callee, :callee, :src_ip, :user_agent,
                     NOW(), NOW(), 0, 0,
                     'FAILED', 'NO_ROUTE_FOUND', 'unbillable', NOW())
                """),
                {
                    "uuid": cdr_uuid,
                    "sip_id": row.id,
                    "user_id": row.uid,
                    "reseller_id": row.parent_id,
                    "caller": caller_id,
                    "callee": extension,
                    "src_ip": src_ip,
                    "user_agent": user_agent,
                },
            )
            session.commit()

            await agi.set_variable("CDR_UUID", cdr_uuid)

            # Play announcement directly from AGI
            await agi.answer()
            await agi.exec("Wait", "0.5")
            await agi.exec("Playback", "IVR/wrong_number")
            await agi.set_variable("ROUTE_ACTION", "REJECT")
            await agi.verbose(f"rSwitch: No route for {extension} — played wrong_number")
            return

        # Weighted random selection among same-priority routes
        primary = _weighted_select(routes)
        # Failover = next best route (different trunk)
        remaining = [r for r in routes if r.tid != primary.tid]

        # Pre-flight reachability check: skip trunks whose qualify status is
        # Unreachable so we don't blackhole the call into fake ringback.
        from monitoring.fs_monitor import get_monitor
        ami = get_monitor()

        def _ep(r) -> str:
            return f"trunk-{r.trunk_direction}-{r.tid}"

        if not ami.is_trunk_available(_ep(primary)):
            promoted = next((r for r in remaining if ami.is_trunk_available(_ep(r))), None)
            if promoted is not None:
                await agi.verbose(
                    f"rSwitch: trunk {_ep(primary)} unreachable — using {_ep(promoted)}"
                )
                primary = promoted
                remaining = [r for r in routes if r.tid != primary.tid]
            else:
                # No reachable trunk — record CDR honestly and reject.
                cdr_uuid = str(uuid.uuid4())
                session.execute(
                    text("""
                        INSERT INTO call_records
                        (uuid, sip_account_id, user_id, reseller_id, call_flow,
                         caller, callee, destination, outgoing_trunk_id,
                         src_ip, user_agent,
                         call_start, disposition, status, hangup_cause, created_at)
                        VALUES
                        (:uuid, :sip_id, :user_id, :reseller_id, 'sip_to_trunk',
                         :caller, :callee, :destination, :trunk_id,
                         :src_ip, :user_agent,
                         NOW(), 'UNREACHABLE', 'completed', 503, NOW())
                    """),
                    {
                        "uuid": cdr_uuid,
                        "sip_id": row.id,
                        "user_id": row.uid,
                        "reseller_id": row.parent_id,
                        "caller": caller_id,
                        "callee": extension,
                        "destination": extension,
                        "trunk_id": primary.tid,
                        "src_ip": src_ip,
                        "user_agent": user_agent,
                    },
                )
                session.commit()
                await agi.set_variable("CDR_UUID", cdr_uuid)
                await agi.set_variable("ROUTE_ACTION", "REJECT")
                await agi.set_variable("ROUTE_REJECT_REASON", "trunk_unreachable")
                await agi.verbose(
                    f"rSwitch: all trunks unreachable for {extension} — rejected"
                )
                return

        # Drop any unreachable failover candidates so the bridge doesn't
        # blackhole into them either.
        remaining = [r for r in remaining if ami.is_trunk_available(_ep(r))]

        # Concurrent call limit of the TRUNK (trunks.max_channels): a full trunk is
        # skipped for the next route's trunk; none with room = 486 Busy.
        picked = await channel_limit.apply_trunk_limit(
            agi, primary, remaining,
            channel_limit.get_mode(session, key=channel_limit.TRUNK_SETTING),
            sip_id=row.id, user_id=row.uid)
        if picked is None:
            await self._reject(agi, session, "TRUNK_CHANNEL_LIMIT",
                               caller=caller_id, callee=extension, src_ip=src_ip,
                               user_agent=user_agent, sip_id=row.id,
                               user_id=row.uid, reseller_id=row.parent_id)
            await agi.verbose(f"rSwitch: every trunk for {extension} is full — busy")
            return
        primary, remaining = picked

        # 8. Apply dial manipulation
        dial_number = extension

        # Remove prefix
        if primary.remove_prefix and dial_number.startswith(primary.remove_prefix):
            dial_number = dial_number[len(primary.remove_prefix):]

        # Add prefix
        if primary.add_prefix:
            dial_number = primary.add_prefix + dial_number

        # BD MNP auto-convert (after remove/add prefix)
        if primary.mnp_enabled:
            # Reject malformed BD mobile numbers (wrong digit count) before they
            # reach the carrier. Without an MNP prefix the carrier answers them
            # with '503 No Treatment Reached', so dialing out only burns ASR and
            # leaves a confusing 503 instead of an auditable rejection reason.
            if is_malformed_bd_mobile(dial_number):
                await self._reject(
                    agi, session, "INVALID_BD_NUMBER",
                    caller=caller_id, callee=extension,
                    src_ip=src_ip, user_agent=user_agent,
                    sip_id=row.id, user_id=row.uid, reseller_id=row.parent_id,
                )
                await agi.verbose(
                    f"rSwitch: invalid BD number {extension} "
                    f"(dial {dial_number}) — rejected, not dialed"
                )
                return
            dial_number = apply_bd_mnp(dial_number)

        # Tech prefix
        if primary.tech_prefix:
            dial_number = primary.tech_prefix + dial_number

        # 9. Build dial string
        trunk_endpoint = f"trunk-{primary.trunk_direction}-{primary.tid}"
        dial_string = trunk(dial_number, trunk_endpoint)

        # Failover trunk (next best from remaining, excluding primary trunk)
        failover_string = ""
        if remaining:
            failover = remaining[0]
            fo_number = extension
            if failover.remove_prefix and fo_number.startswith(failover.remove_prefix):
                fo_number = fo_number[len(failover.remove_prefix):]
            if failover.add_prefix:
                fo_number = failover.add_prefix + fo_number
            if failover.mnp_enabled:
                fo_number = apply_bd_mnp(fo_number)
            if failover.tech_prefix:
                fo_number = failover.tech_prefix + fo_number
            fo_endpoint = f"trunk-{failover.trunk_direction}-{failover.tid}"
            failover_string = trunk(fo_number, fo_endpoint)

        # 10. Determine CLI
        cli_name = row.caller_id_name or username
        cli_num = row.caller_id_number or caller_id
        # Random Caller ID: present the pool number chosen during billing-identity
        # resolution (the owner of which is the billed party). Applied before trunk
        # cli_mode so route override/hide still wins (matches PHP policy).
        if random_cli_num:
            cli_num = random_cli_num

        if primary.cli_mode == "override" and primary.cli_override_number:
            cli_num = primary.cli_override_number
        elif primary.cli_mode == "hide":
            cli_num = extension

        # 11. Create CDR
        cdr_uuid = str(uuid.uuid4())
        session.execute(
            text("""
                INSERT INTO call_records
                (uuid, sip_account_id, origin_sip_account_id, user_id, reseller_id, call_flow,
                 caller, origin_caller, callee, destination, outgoing_trunk_id,
                 src_ip, user_agent,
                 call_start, disposition, status, created_at)
                VALUES
                (:uuid, :sip_id, :origin_sip_id, :user_id, :reseller_id, 'sip_to_trunk',
                 :caller, :origin_caller, :callee, :destination, :trunk_id,
                 :src_ip, :user_agent,
                 NOW(), 'ANSWERED', 'in_progress', NOW())
            """),
            {
                "uuid": cdr_uuid,
                "sip_id": bill_sip_id,
                # Actual originating SIP account + its caller — preserved for
                # investigation even though billing/display use the CLI owner B.
                "origin_sip_id": row.id,
                "user_id": bill_uid,
                "reseller_id": bill_parent_id,
                # Record the presented CLI as the caller. For Random CLI this is
                # the random pool number actually sent to the destination (so the
                # CDR shows the random number, not the originating device).
                "caller": cli_num if random_cli_num else caller_id,
                "origin_caller": caller_id,
                "callee": extension,
                "destination": dial_number,
                "trunk_id": primary.tid,
                "src_ip": src_ip,
                "user_agent": user_agent,
            },
        )
        session.commit()

        # 12. Set channel variables for dialplan
        await agi.set_variable("ROUTE_ACTION", "DIAL")
        await agi.set_variable("ROUTE_DIAL_STRING", dial_string)
        await agi.set_variable("ROUTE_FAILOVER", failover_string)
        await agi.set_variable("ROUTE_DIAL_TIMEOUT", "90")
        await agi.set_variable("ROUTE_CLI_NAME", cli_name)
        await agi.set_variable("ROUTE_CLI_NUM", cli_num)
        await agi.set_variable("CDR_UUID", cdr_uuid)
        await agi.set_variable("RECORD_CALL", "1" if row.allow_recording else "0")

        # Set absolute timeout for prepaid credit control
        max_dur = await agi.get_variable("RSWITCH_MAX_DURATION")
        if max_dur:
            await agi.set_variable("CHANNEL(ABSOLUTE_TIMEOUT)", max_dur)
            await agi.verbose(f"rSwitch: ABSOLUTE_TIMEOUT set to {max_dur}s")

        # Store call metadata in Redis for credit control safety-net
        try:
            r = _get_redis()
            call_key = f"rswitch:active_call:{cdr_uuid}"
            r.setex(call_key, 14400, json.dumps({
                "user_id": int(row.uid),
                "reseller_id": int(row.parent_id) if row.parent_id else None,
                "billing_type": row.billing_type,
                "rate_per_minute": float(rate_per_minute),
                "channel": channel,
                # FreeSWITCH UUID: what credit control and reseller blocks hang up by.
                "uuid": agi.get_unique_id(),
                "start_time": time.time(),
            }))
        except Exception as e:
            logger.warning(f"rSwitch: Failed to store credit control metadata: {e}")

        await agi.verbose(
            f"rSwitch: Route {extension} via {primary.trunk_name} "
            f"({dial_string}), failover={failover_string or 'none'}"
        )
