"""The FreeSWITCH dialplan only hands calls with safe destination numbers to the engine."""

import re
from pathlib import Path

import pytest

CONF = Path(__file__).resolve().parents[2] / "docker" / "freeswitch" / "conf" / "dialplan"


def _expression(name):
    xml = (CONF / name).read_text()
    return re.search(r'field="destination_number" expression="([^"]+)"', xml).group(1)


@pytest.mark.parametrize("name", ["from-internal.xml", "from-trunk.xml"])
@pytest.mark.parametrize("dest", ["880171,sofia/gateway/x/1", "{a=b}1", "1|2", "a b", "1:_:2", "1^2", "[x]1"])
def test_unsafe_destination_does_not_match(name, dest):
    assert re.search(_expression(name), dest) is None


@pytest.mark.parametrize("name", ["from-internal.xml", "from-trunk.xml"])
@pytest.mark.parametrize("dest", ["8801711000000", "+8801711000000", "*99#", "09603519000"])
def test_normal_destination_matches(name, dest):
    assert re.search(_expression(name), dest) is not None


def test_phone_calls_ignore_the_rtp_marker_bit():
    """Some dialers set the RTP marker bit on every packet. FreeSWITCH flushes its
    read buffer on each one, so every frame reads as comfort noise and the bridge
    sends nothing to the carrier: the callee hears silence (RG, 4 Dec 2026, half of
    all answered calls). The flag must be set before the RTP session starts."""
    xml = (CONF / "from-internal.xml").read_text()
    bugs = xml.find('data="rtp_manual_rtp_bugs=IGNORE_MARK_BIT"')
    socket = xml.find('application="socket"')
    assert bugs != -1, "from-internal must set rtp_manual_rtp_bugs=IGNORE_MARK_BIT"
    assert bugs < socket
