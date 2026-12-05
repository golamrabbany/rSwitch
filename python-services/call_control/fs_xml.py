"""SIP directory and ACLs for FreeSWITCH, served over mod_xml_curl.

Replaces the Asterisk realtime tables (ps_endpoints, ps_auths, ps_aors,
ps_endpoint_id_ips). FreeSWITCH POSTs here when a phone registers or calls
(section=directory) and on reloadacl (section=configuration, acl.conf); the
answer comes straight from sip_accounts and trunks, so there is no second copy
of the accounts to keep in step. Laravel only has to flush FreeSWITCH's cache
when an account changes.

Who is in the directory mirrors who had ps_* rows: SipAccountController and
UserObserver deprovision an account when it or its user stops being active.

The XML is built from escaped strings; nothing here parses input XML.
"""

import base64
import hmac
import ipaddress
import logging
import secrets
from typing import Optional
from xml.sax.saxutils import quoteattr

from sqlalchemy import text

logger = logging.getLogger(__name__)

NOT_FOUND = ('<document type="freeswitch/xml"><section name="result">'
             '<result status="not found"/></section></document>')

# Cache each user in FreeSWITCH for 5 minutes; Laravel flushes on change.
_USER_CACHE_MS = "300000"
# sip_accounts.codec_allow (Asterisk names) -> FreeSWITCH codec names this build has.
# RG's endpoints all ran ps_endpoints.allow = ulaw,alaw,g729, the same list as
# codec_allow; codecs the build lacks (opus) are dropped, as Asterisk never offered them.
_CODEC_NAMES = {"ulaw": "PCMU", "alaw": "PCMA", "g729": "G729"}
_FALLBACK_CODEC = "PCMU"

# How FreeSWITCH reaches a registered user when the engine bridges to
# user/<name>@<domain> (inbound DID, SIP-to-SIP, ring groups). Literal ${...}:
# FreeSWITCH expands these per call.
_DOMAIN_PARAMS = ('<params><param name="dial-string" value="{presence_id=${dialed_user}@${dialed_domain}}'
                  '${sofia_contact(${dialed_user}@${dialed_domain})}"/></params>')

# Static fallback lists (docker/freeswitch/conf/autoload_configs/acl.conf.xml)
# that must survive when this answer replaces the file.
_ESL_CLIENTS = ("127.0.0.0/8", "172.16.0.0/12")

_USER_SQL = text("""
    SELECT s.id, s.username, s.password, s.auth_type, s.allowed_ips,
           s.caller_id_name, s.caller_id_number, s.codec_allow
    FROM sip_accounts s
    JOIN users u ON u.id = s.user_id
    WHERE s.username = :username AND s.status = 'active' AND u.status = 'active'
    LIMIT 1
""")

_IP_USERS_SQL = text("""
    SELECT s.id, s.username, s.password, s.auth_type, s.allowed_ips,
           s.caller_id_name, s.caller_id_number, s.codec_allow
    FROM sip_accounts s
    JOIN users u ON u.id = s.user_id
    WHERE s.auth_type = 'ip' AND s.status = 'active' AND u.status = 'active'
""")

_TRUNK_IPS_SQL = text("""
    SELECT host, incoming_ip_acl FROM trunks WHERE status = 'active' ORDER BY id
""")


def _ips(raw) -> list[str]:
    """Valid single IPs from a comma-separated column; anything else is dropped."""
    return [n.split("/")[0] for n in _networks(raw) if n.endswith(("/32", "/128"))]


def _networks(raw) -> list[str]:
    """Valid IPs and CIDR ranges as CIDR strings (an IP becomes /32). Hostnames
    and junk are dropped with a warning: an ACL can only hold addresses."""
    out = []
    for part in str(raw or "").split(","):
        part = part.strip()
        if not part:
            continue
        try:
            out.append(str(ipaddress.ip_network(part, strict=False)))
        except ValueError:
            logger.warning(f"fs_xml: ignoring non-IP ACL entry {part!r}")
    return out


def _param(name: str, value: str) -> str:
    return f"<param name={quoteattr(name)} value={quoteattr(value)}/>"


def _variable(name: str, value: str) -> str:
    return f"<variable name={quoteattr(name)} value={quoteattr(value)}/>"


def _codecs(codec_allow) -> str:
    names = []
    for c in str(codec_allow or "").split(","):
        name = _CODEC_NAMES.get(c.strip().lower())
        if name and name not in names:
            names.append(name)
    return ",".join(names) or _FALLBACK_CODEC


def _servable(row: dict) -> bool:
    """Only entries that cannot pass digest auth without a real secret."""
    if row.get("auth_type") in ("password", "both"):
        return bool(row.get("password"))
    if row.get("auth_type") == "ip":
        return bool(_ips(row.get("allowed_ips")))
    return False


def _user_xml(row: dict) -> str:
    params = []
    if row["auth_type"] in ("password", "both"):
        params.append(_param("password", row["password"]))
    if row["auth_type"] == "ip":
        # IP accounts are identified only by the sip_ips ACL (cidr below). They
        # still get a password -- random, never stored, never shown -- so a digest
        # challenge can never be answered for them.
        params.append(_param("password", secrets.token_urlsafe(32)))
        params.append(_param("cidr", ",".join(f"{ip}/32" for ip in _ips(row.get("allowed_ips")))))
    variables = [
        _variable("user_context", "from-internal"),
        _variable("rswitch_sip_id", str(row["id"])),
        _variable("effective_caller_id_name", row.get("caller_id_name") or ""),
        _variable("effective_caller_id_number", row.get("caller_id_number") or ""),
        _variable("absolute_codec_string", _codecs(row.get("codec_allow"))),
    ]
    return (f"<user id={quoteattr(row['username'])} cacheable=\"{_USER_CACHE_MS}\">"
            f"<params>{''.join(params)}</params>"
            f"<variables>{''.join(variables)}</variables></user>")


def _directory(domain: str, users_xml: str) -> str:
    return ('<document type="freeswitch/xml"><section name="directory">'
            f"<domain name={quoteattr(domain)}>{_DOMAIN_PARAMS}<groups><group name=\"default\"><users>"
            f"{users_xml}</users></group></groups></domain></section></document>")


def render_user(row: dict, domain: str) -> str:
    """Directory answer for one SIP account."""
    return _directory(domain, _user_xml(row))


def render_acl(trunk_ips: list[str], domain: str) -> str:
    """acl.conf with the trunks list (carrier IPs) and sip_ips (IP-auth accounts)."""
    trunk_nodes = "".join(f'<node type="allow" cidr="{net}"/>' for net in _networks(",".join(trunk_ips)))
    esl_nodes = "".join(f'<node type="allow" cidr="{c}"/>' for c in _ESL_CLIENTS)
    return ('<document type="freeswitch/xml"><section name="configuration">'
            '<configuration name="acl.conf" description="Network Lists"><network-lists>'
            f'<list name="trunks" default="deny">{trunk_nodes}</list>'
            f'<list name="sip_ips" default="deny"><node type="allow" domain={quoteattr(domain)}/></list>'
            f'<list name="esl_clients" default="deny">{esl_nodes}</list>'
            "</network-lists></configuration></section></document>")


def _authorized(auth_header: str, secret: str) -> bool:
    if not secret or not auth_header or not auth_header.startswith("Basic "):
        return False
    try:
        user, _, given = base64.b64decode(auth_header[6:]).decode().partition(":")
    except Exception:
        return False
    return user == "freeswitch" and hmac.compare_digest(given.encode(), secret.encode())


def render_listen_user(user: str, record: dict, domain: str) -> str:
    """Directory answer for a one-time WebRTC listen user (context webrtc-listen)."""
    variables = [
        _variable("user_context", "webrtc-listen"),
        _variable("listen_target_uuid", str(record.get("target_uuid", ""))),
        _variable("listen_admin_id", str(record.get("admin_id", ""))),
        _variable("listen_linked_id", str(record.get("linked_id", ""))),
        _variable("listen_user", user),
    ]
    return _directory(domain, (
        f"<user id={quoteattr(user)} cacheable=\"0\">"
        f"<params>{_param('password', str(record.get('password', '')))}</params>"
        f"<variables>{''.join(variables)}</variables></user>"))


def handle_xml_request(form: dict, auth_header: str, session, secret: str,
                       domain: str, redis_client=None) -> tuple[int, str]:
    """(HTTP status, body) for one mod_xml_curl request."""
    if not _authorized(auth_header, secret):
        return 401, ""

    section = form.get("section", "")
    if section == "directory":
        profile = form.get("sip_profile")
        username = form.get("user", "")
        from monitoring.webrtc_listen import listen_domain, take_credential
        wl_domain = listen_domain(domain)
        if profile == "webrtc" or username.startswith("wl-") or form.get("domain") == wl_domain:
            # The webrtc profile serves only one-time listen users, in the listen
            # domain only, never SIP accounts; a wl- user is never looked up as a
            # SIP account, and the listen domain holds nothing else. FreeSWITCH
            # caches users by user@domain (not by profile), so the domain check is
            # what keeps a phone cached from the internal profile out. Profile and
            # domain are checked first so a wl- user presented elsewhere does not
            # consume its credential.
            if (profile != "webrtc" or form.get("domain") != wl_domain
                    or not username.startswith("wl-") or redis_client is None):
                return 200, NOT_FOUND
            record = take_credential(redis_client, username)
            if not record:
                return 200, NOT_FOUND
            return 200, render_listen_user(username, record, wl_domain)
        if form.get("purpose") == "network-list":
            rows = [dict(r._mapping) if hasattr(r, "_mapping") else r
                    for r in session.execute(_IP_USERS_SQL).fetchall()]
            return 200, _directory(domain, "".join(_user_xml(r) for r in rows if _servable(r)))
        if not username:
            return 200, NOT_FOUND
        row: Optional[dict] = session.execute(_USER_SQL, {"username": username}).mappings().first()
        if not row or not _servable(dict(row)):
            return 200, NOT_FOUND
        return 200, render_user(dict(row), domain)

    if section == "configuration" and form.get("key_value") == "acl.conf":
        ips = []
        for r in session.execute(_TRUNK_IPS_SQL).fetchall():
            ips.append(r.host or "")
            ips.extend(_networks(r.incoming_ip_acl))
        return 200, render_acl(ips, domain)

    return 200, NOT_FOUND
