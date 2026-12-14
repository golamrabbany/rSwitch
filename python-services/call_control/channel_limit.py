"""Concurrent call limits: per SIP account (sip_accounts.max_channels) and per
client account, all its SIP accounts together (users.max_channels).

Counting lives in FreeSWITCH, not here: every outbound call runs
`limit hash rswitch_sip <sip id> -1` (count only, never refuse by itself).
mod_hash increments under a lock and leaves this call's position in the
channel variable `limit_usage` (1 for the first live call, 2 for the next...),
and FreeSWITCH releases the slot by itself when the channel hangs up. So the
count cannot leak, and it survives an engine restart.

The engine then decides, by the System Setting `sip_channel_limit_mode`:
  off      no counting at all
  log      count; log "would reject" when over the limit, but let the call through
  enforce  count; refuse the call when its position is over max_channels

The trunk limit (trunks.max_channels, realm rswitch_trunk keyed by trunk id,
setting `trunk_channel_limit_mode`) counts outgoing calls per trunk: a full trunk
is skipped for the next trunk on the route (pick_trunk); a failover dial moves the
call's slot to the failover trunk (move_slot).

The client-account limit works the same way in its own realm (rswitch_acct,
keyed by the user id of the account that owns the calling SIP account), under
its own setting `account_channel_limit_mode`.

Anything unexpected (setting unreadable, FreeSWITCH reply without a count)
lets the call through: a broken limiter must never stop traffic.
"""

import logging
import time

from sqlalchemy import text

logger = logging.getLogger(__name__)

REALM = "rswitch_sip"
ACCOUNT_REALM = "rswitch_acct"
SETTING = "sip_channel_limit_mode"
ACCOUNT_SETTING = "account_channel_limit_mode"
TRUNK_REALM = "rswitch_trunk"
TRUNK_SETTING = "trunk_channel_limit_mode"
MODES = ("off", "log", "enforce")
_CACHE_SECONDS = 15.0
_caches: dict = {SETTING: {"mode": None, "at": 0.0}, ACCOUNT_SETTING: {"mode": None, "at": 0.0},
                 TRUNK_SETTING: {"mode": None, "at": 0.0}}
_cache = _caches[SETTING]  # the SIP limit's entry (kept under its old name)


def get_mode(session, now: float | None = None, key: str = SETTING) -> str:
    """The configured mode, re-read from system_settings at most every 15 s."""
    now = time.monotonic() if now is None else now
    cache = _caches.setdefault(key, {"mode": None, "at": 0.0})
    if cache["mode"] is not None and now - cache["at"] < _CACHE_SECONDS:
        return cache["mode"]
    try:
        value = session.execute(
            text("SELECT value FROM system_settings WHERE `key` = :key LIMIT 1"), {"key": key}
        ).scalar()
        mode = value if value in MODES else "off"
    except Exception as e:
        logger.warning(f"channel limit: cannot read {key} ({e}); keeping {cache['mode'] or 'off'}")
        try:
            session.rollback()
        except Exception:
            pass
        mode = cache["mode"] or "off"
    cache.update(mode=mode, at=now)
    return mode


async def release(conn, realm: str, resource) -> None:
    """Give this call's slot in `realm` back (a refused call, before its hangup)."""
    try:
        await conn.api(f"uuid_limit_release {conn.get_unique_id()} hash {realm} {int(resource)}")
    except Exception as e:
        logger.warning(f"channel limit: release {realm}/{resource} failed: {e}")


async def admit(conn, sip_id: int, username: str, max_channels, mode: str, *,
                realm: str = REALM, kind: str = "sip") -> bool:
    """Count this call against its SIP account (or, with realm=ACCOUNT_REALM, its
    client account). False = refuse it (enforce mode only).

    A refused call gives its slot back at once, so it does not hold a place
    while it is being hung up.
    """
    if mode not in ("log", "enforce"):
        return True

    resource = str(int(sip_id))
    # A failed `limit` leaves the previous call's position in limit_usage (e.g. 601
    # from a full trunk just tried): clear it, so a failure reads as "no count".
    getattr(conn, "channel_vars", {}).pop("variable_limit_usage", None)
    await conn.exec("limit", f"hash {realm} {resource} -1")
    raw = await conn.get_variable("limit_usage")
    try:
        usage = int(raw)
    except (TypeError, ValueError):
        logger.warning(f"channel limit: no count for sip {username} (limit_usage={raw!r}); call allowed")
        return True

    try:
        limit = int(max_channels or 0)
    except (TypeError, ValueError):
        limit = 0
    if limit <= 0 or usage <= limit:
        return True

    tag = {"sip": "CHANNEL_LIMIT", "trunk": "TRUNK_CHANNEL_LIMIT"}.get(kind, "ACCOUNT_CHANNEL_LIMIT")
    if mode == "log":
        logger.warning(f"{tag} would reject {kind}={username} usage={usage} max={limit}")
        return True

    logger.warning(f"{tag} reject {kind}={username} usage={usage} max={limit}")
    await conn.api(f"uuid_limit_release {conn.get_unique_id()} hash {realm} {resource}")
    return False


async def pick_trunk(conn, candidates: list, mode: str):
    """The first route (in preference order) whose trunk has room, its slot kept.

    `candidates` are route rows with `tid` and `trunk_max_channels`. A trunk on
    several routes is counted once. None = every trunk is full (enforce only):
    no slot is held then. Off: the first route, nothing counted.
    """
    if not candidates:
        return None
    if mode not in ("log", "enforce"):
        return candidates[0]
    seen = set()
    for r in candidates:
        if r.tid in seen:
            continue
        seen.add(r.tid)
        if await admit(conn, r.tid, f"trunk {r.tid}", r.trunk_max_channels, mode,
                       realm=TRUNK_REALM, kind="trunk"):
            return r
    return None


async def has_room(conn, tid: int, max_channels) -> bool:
    """Whether a trunk can take one more call now (failover candidates).
    No limit, or no readable count from FreeSWITCH = room."""
    try:
        limit = int(max_channels or 0)
    except (TypeError, ValueError):
        limit = 0
    if limit <= 0:
        return True
    try:
        usage = int(str(await conn.api(f"limit_usage hash {TRUNK_REALM} {int(tid)}")).strip())
    except Exception:
        return True
    return usage < limit


async def move_slot(conn, from_tid: int, to_tid: int) -> None:
    """A failover dial: give the primary trunk's slot back, count the failover trunk.
    Count only: the call already passed admission, so this never refuses it."""
    await release(conn, TRUNK_REALM, from_tid)
    try:
        await conn.exec("limit", f"hash {TRUNK_REALM} {int(to_tid)} -1")
    except Exception as e:
        logger.warning(f"channel limit: count on failover trunk {to_tid} failed: {e}")


async def apply_trunk_limit(conn, primary, remaining: list, mode: str, *, sip_id, user_id):
    """The outbound handler's trunk step: (route to dial, failover candidates), or
    None when every trunk is full (enforce): the call's SIP and account slots are
    given back then, so a refused call holds nothing.

    The chosen trunk's id goes in the channel variable `rswitch_trunk_slot`, for
    flows.run_outbound to move the slot on a failover dial. In enforce mode only
    failover candidates with room are kept.
    """
    if mode not in ("log", "enforce"):
        return primary, remaining
    chosen = await pick_trunk(conn, [primary] + list(remaining), mode)
    if chosen is None:
        await release(conn, REALM, sip_id)
        await release(conn, ACCOUNT_REALM, user_id)
        return None
    routes = [primary] + list(remaining)
    # Trunks ahead of the chosen one in the order were just found full.
    full = {r.tid for r in routes[:routes.index(chosen)]} if mode == "enforce" else set()
    rest = [r for r in routes if r.tid != chosen.tid and r.tid not in full]
    if mode == "enforce":
        rest = [r for r in rest if await has_room(conn, r.tid, r.trunk_max_channels)]
    await conn.set_variable("rswitch_trunk_slot", str(int(chosen.tid)))
    return chosen, rest
