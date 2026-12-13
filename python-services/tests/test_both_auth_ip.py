"""auth_type=both: password AND source IP. FreeSWITCH checks only the password,
so the outbound handler enforces the IP half that Asterisk's identify_by=ip did."""

from call_control.outbound_handler import _ip_allowed


def test_ip_in_list_allowed():
    assert _ip_allowed("1.2.3.4", "9.9.9.9, 1.2.3.4")


def test_ip_not_in_list_rejected():
    assert not _ip_allowed("5.5.5.5", "9.9.9.9,1.2.3.4")


def test_prefix_of_an_allowed_ip_is_not_allowed():
    assert not _ip_allowed("1.2.3.4", "1.2.3.40")


def test_empty_list_or_ip_rejected():
    assert not _ip_allowed("1.2.3.4", "")
    assert not _ip_allowed("1.2.3.4", None)
    assert not _ip_allowed("", "1.2.3.4")


def test_ip_rule_applies_to_ip_and_both_but_not_password():
    from call_control.outbound_handler import _needs_ip_check
    assert _needs_ip_check("ip") and _needs_ip_check("both")
    assert not _needs_ip_check("password")
