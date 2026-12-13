"""Which trunk an inbound call came from.

Asterisk matched the source IP against ps_endpoint_id_ips and named the PJSIP
endpoint (trunk-{direction}-{id}); the handlers read that as TRUNK_ENDPOINT.
FreeSWITCH only tells us the source IP, so match it the same way here.
"""

import ipaddress
from typing import Optional

from sqlalchemy import text


def trunk_endpoint_for_ip(session, ip: str) -> Optional[str]:
    """trunk-{direction}-{id} of the active trunk whose host or incoming_ip_acl is ip."""
    if not ip:
        return None
    rows = session.execute(
        text("""
            SELECT id, direction, host, incoming_ip_acl, status
            FROM trunks
            WHERE status = 'active'
            ORDER BY id
        """)
    ).fetchall()
    try:
        addr = ipaddress.ip_address(ip)
    except ValueError:
        return None
    for r in sorted(rows, key=lambda r: r.id):
        if r.status != "active":
            continue
        entries = [r.host or ""] + str(r.incoming_ip_acl or "").split(",")
        if any(_contains(entry.strip(), addr) for entry in entries):
            return f"trunk-{r.direction}-{r.id}"
    return None


def _contains(entry: str, addr) -> bool:
    """entry is an IP or CIDR range (as ps_endpoint_id_ips.match allowed)."""
    if not entry:
        return False
    try:
        return addr in ipaddress.ip_network(entry, strict=False)
    except ValueError:
        return False
