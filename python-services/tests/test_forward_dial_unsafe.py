"""A malformed forward destination must only disable the forward.

call_forward_destination is free text. A value like '01711-234567' makes the
dial-string builder raise UnsafeDialTarget; if that escapes, InboundCallHandler
turns it into REJECT and EVERY call to that SIP account plays the no-service
prompt. Under Asterisk only the forward leg failed.
"""

from types import SimpleNamespace

from call_control.inbound_handler import InboundCallHandler


class Session:
    """First query (is the destination a SIP account?) -> no; second (route) -> a route."""

    def __init__(self):
        self.calls = 0

    def execute(self, sql, params=None):
        self.calls += 1
        if self.calls == 1:
            return SimpleNamespace(first=lambda: None)
        route = SimpleNamespace(remove_prefix=None, add_prefix=None, mnp_enabled=False,
                                tid=4, trunk_direction="both")
        return SimpleNamespace(first=lambda: route)


async def test_unsafe_forward_destination_gives_no_forward():
    dial = await InboundCallHandler()._build_forward_dial(Session(), "01711-234567", sip=None)
    assert dial is None


async def test_normal_forward_destination_still_builds():
    dial = await InboundCallHandler()._build_forward_dial(Session(), "01711234567", sip=None)
    assert dial == "sofia/gateway/trunk-both-4/01711234567"
