"""Per-SIP-account concurrent call limit (sip_accounts.max_channels).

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

Anything unexpected (setting unreadable, FreeSWITCH reply without a count)
lets the call through: a broken limiter must never stop traffic.
"""

import logging
import time

from sqlalchemy import text

logger = logging.getLogger(__name__)

REALM = "rswitch_sip"
MODES = ("off", "log", "enforce")
_CACHE_SECONDS = 15.0
_cache: dict = {"mode": None, "at": 0.0}


def get_mode(session, now: float | None = None) -> str:
    """The configured mode, re-read from system_settings at most every 15 s."""
    now = time.monotonic() if now is None else now
    if _cache["mode"] is not None and now - _cache["at"] < _CACHE_SECONDS:
        return _cache["mode"]
    try:
        value = session.execute(
            text("SELECT value FROM system_settings WHERE `key` = 'sip_channel_limit_mode' LIMIT 1")
        ).scalar()
        mode = value if value in MODES else "off"
    except Exception as e:
        logger.warning(f"channel limit: cannot read sip_channel_limit_mode ({e}); keeping {_cache['mode'] or 'off'}")
        try:
            session.rollback()
        except Exception:
            pass
        mode = _cache["mode"] or "off"
    _cache.update(mode=mode, at=now)
    return mode


async def admit(conn, sip_id: int, username: str, max_channels, mode: str) -> bool:
    """Count this call against its SIP account. False = refuse it (enforce mode only).

    A refused call gives its slot back at once, so it does not hold a place
    while it is being hung up.
    """
    if mode not in ("log", "enforce"):
        return True

    resource = str(int(sip_id))
    await conn.exec("limit", f"hash {REALM} {resource} -1")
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

    if mode == "log":
        logger.warning(f"CHANNEL_LIMIT would reject sip={username} usage={usage} max={limit}")
        return True

    logger.warning(f"CHANNEL_LIMIT reject sip={username} usage={usage} max={limit}")
    await conn.api(f"uuid_limit_release {conn.get_unique_id()} hash {REALM} {resource}")
    return False
