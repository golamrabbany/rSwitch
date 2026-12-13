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
