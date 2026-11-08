"""FreeSWITCH dial strings built by the call handlers (were PJSIP/... strings)."""

from call_control.dialstring import ring_all, sip_user, trunk, trunk_id


def test_sip_user():
    assert sip_user("1001") == "user/1001@rswitch.local"


def test_trunk_uses_gateway_named_like_the_old_pjsip_endpoint():
    assert trunk("8801711000000", "trunk-both-4") == "sofia/gateway/trunk-both-4/8801711000000"


def test_ring_all_rings_every_member_at_once():
    # Asterisk joined members with '&'; FreeSWITCH rings comma-separated targets simultaneously.
    assert ring_all(["a", "b"]) == "user/a@rswitch.local,user/b@rswitch.local"


def test_trunk_id_from_gateway_dial_string():
    assert trunk_id("sofia/gateway/trunk-both-4/880171") == 4
    assert trunk_id("sofia/gateway/trunk-outgoing-12/880171") == 12


def test_trunk_id_of_a_sip_user_is_none():
    assert trunk_id("user/1001@rswitch.local") is None
    assert trunk_id("") is None
