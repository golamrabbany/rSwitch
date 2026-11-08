"""FreeSWITCH dial strings, built where the handlers used to build PJSIP/... ones.

Gateways keep the old PJSIP endpoint names (trunk-{direction}-{id}), so route
selection, trunk availability and CDR trunk ids are unchanged.
"""

import re
from typing import Optional

from shared.config import get_settings

_GATEWAY_RE = re.compile(r"sofia/gateway/trunk-(?:outgoing|both|incoming)-(\d+)/")


def sip_user(username: str) -> str:
    """A registered SIP account (was PJSIP/{username})."""
    return f"user/{username}@{get_settings().fs_domain}"


def trunk(number: str, endpoint: str) -> str:
    """A number via a trunk gateway (was PJSIP/{number}@{endpoint})."""
    return f"sofia/gateway/{endpoint}/{number}"


def ring_all(usernames: list[str]) -> str:
    """Ring every SIP account at once (was PJSIP/a&PJSIP/b)."""
    return ",".join(sip_user(u) for u in usernames)


def trunk_id(dial_string: str) -> Optional[int]:
    """The trunk id a dial string goes out through, or None for a SIP account."""
    match = _GATEWAY_RE.search(dial_string or "")
    return int(match.group(1)) if match else None
