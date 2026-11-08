"""Which trunk an inbound call came from.

Asterisk matched the source IP against ps_endpoint_id_ips and named the PJSIP
endpoint (trunk-{direction}-{id}); the handlers read that as TRUNK_ENDPOINT.
FreeSWITCH only tells us the source IP, so match it the same way here.
"""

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
    for r in sorted(rows, key=lambda r: r.id):
        if r.status != "active":
            continue
        ips = {r.host.strip()} if r.host else set()
        if r.incoming_ip_acl:
            ips.update(part.strip() for part in r.incoming_ip_acl.split(",") if part.strip())
        if ip in ips:
            return f"trunk-{r.direction}-{r.id}"
    return None
