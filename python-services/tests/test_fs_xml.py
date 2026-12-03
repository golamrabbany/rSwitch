"""SIP directory and ACLs served to FreeSWITCH (mod_xml_curl), from sip_accounts/trunks.

Replaces the five ps_* realtime tables: FreeSWITCH asks the engine for a user
when a phone registers or calls, and for the ACL lists on reloadacl.
"""

import base64
import xml.dom.minidom
from types import SimpleNamespace

from call_control.fs_xml import NOT_FOUND, handle_xml_request, render_acl, render_user


def account(**kw):
    base = dict(id=5, username="1001", password="s3cret", auth_type="password", codec_allow="ulaw,alaw,g729",
                allowed_ips=None, caller_id_name="Desk", caller_id_number="8809610000001")
    base.update(kw)
    return base


def parse(xml_text):
    return xml.dom.minidom.parseString(xml_text)


def params(doc):
    return {p.getAttribute("name"): p.getAttribute("value") for p in doc.getElementsByTagName("param")}


def variables(doc):
    return {v.getAttribute("name"): v.getAttribute("value") for v in doc.getElementsByTagName("variable")}


def test_password_user_has_password_and_context():
    doc = parse(render_user(account(), "rswitch.local"))
    user = doc.getElementsByTagName("user")[0]
    assert user.getAttribute("id") == "1001"
    assert user.getAttribute("cacheable") == "300000"
    assert params(doc)["password"] == "s3cret"
    v = variables(doc)
    assert v["user_context"] == "from-internal"
    assert v["rswitch_sip_id"] == "5"
    assert v["absolute_codec_string"] == "PCMU,PCMA,G729"
    assert v["effective_caller_id_number"] == "8809610000001"
    assert doc.getElementsByTagName("domain")[0].getAttribute("name") == "rswitch.local"


def test_ip_user_has_cidr_and_never_the_stored_password():
    doc = parse(render_user(account(auth_type="ip", allowed_ips="1.2.3.4, 5.6.7.8"), "rswitch.local"))
    p = params(doc)
    assert p["password"] != "s3cret"   # a random one; see test_ip_user_gets_an_unguessable_password
    cidrs = [x.getAttribute("value") for x in doc.getElementsByTagName("param")
             if x.getAttribute("name") == "cidr"]
    assert cidrs == ["1.2.3.4/32,5.6.7.8/32"]


def test_both_user_has_password_no_cidr():
    # The IP half of "both" is enforced in the outbound handler; a cidr here
    # would let the IP in WITHOUT the password.
    doc = parse(render_user(account(auth_type="both", allowed_ips="1.2.3.4"), "rswitch.local"))
    p = params(doc)
    assert p["password"] == "s3cret"
    assert "cidr" not in p


def test_caller_id_escaped():
    doc = parse(render_user(account(caller_id_name='A&B "x" <y>'), "rswitch.local"))
    assert variables(doc)["effective_caller_id_name"] == 'A&B "x" <y>'


def test_acl_lists_trunk_host_and_extra_ips():
    doc = parse(render_acl(["10.246.31.4", "1.1.1.1", "2.2.2.2"], "rswitch.local"))
    lists = {l.getAttribute("name"): l for l in doc.getElementsByTagName("list")}
    trunk_nodes = [n.getAttribute("cidr") for n in lists["trunks"].getElementsByTagName("node")]
    assert trunk_nodes == ["10.246.31.4/32", "1.1.1.1/32", "2.2.2.2/32"]
    assert lists["trunks"].getAttribute("default") == "deny"
    sip = lists["sip_ips"].getElementsByTagName("node")[0]
    assert sip.getAttribute("domain") == "rswitch.local"


def test_acl_keeps_esl_clients_list():
    # Serving acl.conf replaces the static file entirely; without this list the
    # engine and Laravel would be locked out of ESL after the first reloadacl.
    doc = parse(render_acl([], "rswitch.local"))
    names = [l.getAttribute("name") for l in doc.getElementsByTagName("list")]
    assert "esl_clients" in names


def test_acl_keeps_ranges_and_ignores_non_ip_hosts():
    # ps_endpoint_id_ips.match accepted CIDR ranges, so incoming_ip_acl may hold them.
    doc = parse(render_acl(["sip.carrier.example", "10.0.0.1", "", "10.9.0.0/24"], "rswitch.local"))
    trunks = [l for l in doc.getElementsByTagName("list") if l.getAttribute("name") == "trunks"][0]
    assert [n.getAttribute("cidr") for n in trunks.getElementsByTagName("node")] == ["10.0.0.1/32", "10.9.0.0/24"]


# --- request handling ---------------------------------------------------------

def basic(secret, user="freeswitch"):
    return "Basic " + base64.b64encode(f"{user}:{secret}".encode()).decode()


class StubSession:
    def __init__(self, user_row=None, ip_rows=(), trunk_rows=()):
        self.user_row, self.ip_rows, self.trunk_rows = user_row, list(ip_rows), list(trunk_rows)
        self.queries = []

    def execute(self, sql, params=None):
        q = str(sql)
        self.queries.append((q, params))
        if "FROM trunks" in q:
            return SimpleNamespace(fetchall=lambda: self.trunk_rows)
        if "auth_type = 'ip'" in q:
            return SimpleNamespace(fetchall=lambda: self.ip_rows)
        return SimpleNamespace(mappings=lambda: SimpleNamespace(first=lambda: self.user_row))


def test_route_rejects_bad_secret():
    status, _ = handle_xml_request({"section": "directory", "user": "1001"},
                                   basic("wrong"), StubSession(account()), "right", "rswitch.local")
    assert status == 401


def test_route_rejects_missing_or_empty_secret():
    assert handle_xml_request({}, "", StubSession(), "right", "rswitch.local")[0] == 401
    # An unset secret must not mean "anyone may read SIP passwords".
    assert handle_xml_request({}, basic(""), StubSession(), "", "rswitch.local")[0] == 401


def test_directory_user_lookup():
    session = StubSession(account())
    status, body = handle_xml_request({"section": "directory", "user": "1001", "domain": "rswitch.local"},
                                      basic("right"), session, "right", "rswitch.local")
    assert status == 200
    assert 'id="1001"' in body
    assert session.queries[0][1] == {"username": "1001"}


def test_unknown_user_not_found():
    status, body = handle_xml_request({"section": "directory", "user": "nobody"},
                                      basic("right"), StubSession(None), "right", "rswitch.local")
    assert (status, body) == (200, NOT_FOUND)


def test_network_list_returns_ip_users():
    session = StubSession(ip_rows=[account(username="ipbox", auth_type="ip", allowed_ips="9.9.9.9")])
    status, body = handle_xml_request({"section": "directory", "purpose": "network-list"},
                                      basic("right"), session, "right", "rswitch.local")
    assert status == 200
    assert 'id="ipbox"' in body and "9.9.9.9/32" in body


def test_acl_configuration():
    trunk = SimpleNamespace(host="10.246.31.4", incoming_ip_acl="1.1.1.1")
    status, body = handle_xml_request({"section": "configuration", "key_value": "acl.conf"},
                                      basic("right"), StubSession(trunk_rows=[trunk]), "right", "rswitch.local")
    assert status == 200
    assert "10.246.31.4/32" in body and "1.1.1.1/32" in body


def test_unknown_section_not_found():
    status, body = handle_xml_request({"section": "dialplan"}, basic("right"), StubSession(),
                                      "right", "rswitch.local")
    assert (status, body) == (200, NOT_FOUND)
    status, body = handle_xml_request({"section": "configuration", "key_value": "sofia.conf"},
                                      basic("right"), StubSession(), "right", "rswitch.local")
    assert (status, body) == (200, NOT_FOUND)


# --- no user entry may pass digest auth without a secret -----------------------

def test_ip_user_gets_an_unguessable_password():
    a = params(parse(render_user(account(auth_type="ip", allowed_ips="1.2.3.4", password=""), "d")))
    b = params(parse(render_user(account(auth_type="ip", allowed_ips="1.2.3.4", password=""), "d")))
    assert len(a["password"]) >= 32
    assert a["password"] != b["password"]


def test_password_account_with_empty_password_is_not_served():
    status, body = handle_xml_request({"section": "directory", "user": "1001"}, basic("right"),
                                      StubSession(account(password="")), "right", "rswitch.local")
    assert body == NOT_FOUND


def test_unknown_auth_type_is_not_served():
    status, body = handle_xml_request({"section": "directory", "user": "1001"}, basic("right"),
                                      StubSession(account(auth_type="weird")), "right", "rswitch.local")
    assert body == NOT_FOUND


def test_ip_account_without_any_valid_ip_is_not_served():
    status, body = handle_xml_request({"section": "directory", "user": "1001"}, basic("right"),
                                      StubSession(account(auth_type="ip", allowed_ips="")), "right", "rswitch.local")
    assert body == NOT_FOUND



# --- codecs: RG's 4,002 endpoints all ran ps_endpoints.allow = ulaw,alaw,g729,
# matching sip_accounts.codec_allow. Serve that list, in order, as FreeSWITCH names.

def codecs(row):
    return variables(parse(render_user(account(**row), "d")))["absolute_codec_string"]


def test_codec_allow_order_is_kept():
    assert codecs({"codec_allow": "g729,ulaw"}) == "G729,PCMU"


def test_codecs_this_build_lacks_are_dropped():
    # opus is in 2 RG rows but Asterisk never offered it, and mod_opus is not built.
    assert codecs({"codec_allow": "ulaw,alaw,g729,opus"}) == "PCMU,PCMA,G729"


def test_empty_or_unknown_codec_allow_falls_back_to_pcmu():
    assert codecs({"codec_allow": ""}) == "PCMU"
    assert codecs({"codec_allow": None}) == "PCMU"
    assert codecs({"codec_allow": "speex"}) == "PCMU"


def test_domain_tells_freeswitch_how_to_reach_a_registered_user():
    # Without a dial-string, bridging to user/<name>@<domain> fails with
    # "No dial-string available" (MANDATORY_IE_MISSING) and inbound calls die.
    doc = parse(render_user(account(), "rswitch.local"))
    domain = doc.getElementsByTagName("domain")[0]
    dp = {p.getAttribute("name"): p.getAttribute("value")
          for p in domain.getElementsByTagName("param") if p.parentNode.parentNode is domain}
    assert dp["dial-string"] == ("{presence_id=${dialed_user}@${dialed_domain}}"
                                 "${sofia_contact(${dialed_user}@${dialed_domain})}")
