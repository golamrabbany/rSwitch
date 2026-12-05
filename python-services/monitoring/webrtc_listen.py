"""One-time credentials for WebRTC live listening.

The admin's browser registers to FreeSWITCH with a throwaway `wl-<hex>` user. The
engine mints it (here) and FreeSWITCH's directory lookup consumes it exactly once
(`take_credential`), so a leaked credential is useless after first use or 60 s.
"""
import json
import re
import secrets
from typing import Optional

from monitoring.listen_audit import insert_audit_row
from shared.listen_auth import verify_listen_token

KEY_PREFIX = "rswitch:webrtc_listen:"
TTL_SECONDS = 60

_USER_RE = re.compile(r"^wl-[0-9a-f]{16}$")


def listen_domain(fs_domain: str) -> str:
    """The directory domain listen users live in, apart from the phones' domain.

    FreeSWITCH caches directory users by user@domain, not by sofia profile; the
    webrtc profile forces every lookup into this domain (vars.xml
    webrtc_listen_domain), so a phone account can never authenticate there."""
    return "listen." + fs_domain


def mint_credential(r, admin_id: int, target_uuid: str, linked_id: str) -> dict:
    user = "wl-" + secrets.token_hex(8)
    password = secrets.token_hex(32)
    r.set(
        KEY_PREFIX + user,
        json.dumps({
            "password": password,
            "target_uuid": target_uuid,
            "admin_id": admin_id,
            "linked_id": linked_id,
        }),
        ex=TTL_SECONDS,
    )
    return {"user": user, "password": password}


def take_credential(r, user: str) -> Optional[dict]:
    """Atomically fetch and delete a credential; None if absent or not ours."""
    if not isinstance(user, str) or not _USER_RE.match(user):
        return None
    raw = r.getdel(KEY_PREFIX + user)
    if raw is None:
        return None
    try:
        data = json.loads(raw)
    except (ValueError, TypeError):
        return None
    return data if isinstance(data, dict) else None


def issue_credential(token: str, *, secret: str, now: int, monitor, r, domain: str):
    """Endpoint logic. Returns (http_status, body)."""
    claims = verify_listen_token(token, secret, now)
    if not claims:
        return 401, {"error": "unauthorized"}
    linked_id = str(claims["lid"])
    legs = monitor.get_call_legs(linked_id)
    if not legs or legs[0] is None:
        return 404, {"error": "call_ended"}
    cred = mint_credential(r, int(claims["uid"]), legs[0].unique_id, linked_id)
    # The browser must use the listen domain in its SIP URI and digest realm.
    return 200, {**cred, "domain": listen_domain(domain)}


def build_audit_params(action: str, admin_id: int, data: dict) -> dict:
    return {
        "user_id": admin_id,
        "action": action,
        "auditable_type": "system",
        "auditable_id": 0,
        "new_values": json.dumps(data),
        "ip_address": "0.0.0.0",
        "user_agent": "rswitch-engine",
    }


def write_audit(action: str, admin_id: int, data: dict) -> None:
    """Insert a listen audit row (best-effort, synchronous: call via to_thread)."""
    insert_audit_row(build_audit_params(action, admin_id, data), "webrtc_listen write_audit")
