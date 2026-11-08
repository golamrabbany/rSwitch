"""FreeSWITCH dial strings, built where the handlers used to build PJSIP/... ones.

Gateways keep the old PJSIP endpoint names (trunk-{direction}-{id}), so route
selection, trunk availability and CDR trunk ids are unchanged.

Every target is validated. A FreeSWITCH bridge string treats , | { } [ ] : ^
and whitespace as syntax, and the numbers come from callers: unchecked,
"880171,sofia/gateway/trunk-both-4/900" would ring a second, unrated
destination. The dialplan filters too (docker/freeswitch/conf/dialplan); this
is the second layer, and it raises rather than trying to escape.
"""

import re
from typing import Optional

from shared.config import get_settings

_GATEWAY_RE = re.compile(r"sofia/gateway/trunk-(?:outgoing|both|incoming)-(\d+)/")
_NUMBER_RE = re.compile(r"\+?[0-9*#]{1,32}")
_USERNAME_RE = re.compile(r"[A-Za-z0-9_.+-]{1,64}")
_ENDPOINT_RE = re.compile(r"trunk-(?:outgoing|both|incoming)-\d+")


class UnsafeDialTarget(ValueError):
    """A number, username or gateway name that could alter the bridge string."""


def _check(value: str, pattern: re.Pattern, what: str) -> str:
    if not isinstance(value, str) or not pattern.fullmatch(value):
        raise UnsafeDialTarget(f"refusing to dial {what} {value!r}")
    return value


def sip_user(username: str) -> str:
    """A registered SIP account (was PJSIP/{username})."""
    _check(username, _USERNAME_RE, "SIP user")
    return f"user/{username}@{get_settings().fs_domain}"


def trunk(number: str, endpoint: str) -> str:
    """A number via a trunk gateway (was PJSIP/{number}@{endpoint})."""
    _check(number, _NUMBER_RE, "number")
    _check(endpoint, _ENDPOINT_RE, "gateway")
    return f"sofia/gateway/{endpoint}/{number}"


def ring_all(usernames: list[str]) -> str:
    """Ring every SIP account at once (was PJSIP/a&PJSIP/b)."""
    return ",".join(sip_user(u) for u in usernames)


def trunk_id(dial_string: str) -> Optional[int]:
    """The trunk id a dial string goes out through, or None for a SIP account."""
    match = _GATEWAY_RE.search(dial_string or "")
    return int(match.group(1)) if match else None
