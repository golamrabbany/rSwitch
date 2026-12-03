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


# --- injection: FreeSWITCH bridge strings treat , | { } [ ] : ^ and spaces as syntax.
# A number like "880171,sofia/gateway/trunk-both-4/900" would ring a second,
# unrated destination; "{var=x}..." would set channel variables.

import pytest

from call_control.dialstring import UnsafeDialTarget


@pytest.mark.parametrize("number", [
    "880171,sofia/gateway/trunk-both-4/900",
    "880171|sofia/gateway/x/1",
    "{origination_caller_id_number=1}880171",
    "[leg_timeout=1]880171",
    "880171:_:sofia/gateway/x/1",
    "880 171",
    "880171^",
    "",
    "1" * 33,
])
def test_trunk_rejects_unsafe_numbers(number):
    with pytest.raises(UnsafeDialTarget):
        trunk(number, "trunk-both-4")


@pytest.mark.parametrize("number", ["8801711000000", "+8801711000000", "*99#", "09603519000"])
def test_trunk_accepts_dialable_numbers(number):
    assert trunk(number, "trunk-both-4").endswith("/" + number)


def test_trunk_rejects_endpoint_that_is_not_a_trunk_name():
    with pytest.raises(UnsafeDialTarget):
        trunk("880171", "trunk-both-4/x,user/1001")


@pytest.mark.parametrize("username", ["1001,user/1002", "a{b}", "a b", "a|b", ""])
def test_sip_user_rejects_unsafe_usernames(username):
    with pytest.raises(UnsafeDialTarget):
        sip_user(username)


def test_sip_user_accepts_normal_usernames():
    assert sip_user("09603519000") == "user/09603519000@rswitch.local"
    assert sip_user("alice.desk-2") == "user/alice.desk-2@rswitch.local"


def test_ring_all_rejects_if_any_member_is_unsafe():
    with pytest.raises(UnsafeDialTarget):
        ring_all(["1001", "1002,sofia/gateway/x/1"])
