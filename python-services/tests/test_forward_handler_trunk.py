"""A trunk forward (CFU/CFNR/CFB to a mobile) must create a billed CDR.

The handler used to detect a trunk forward with '@trunk-' in the dial string,
which only matched Asterisk's PJSIP/num@trunk-x-n form. FreeSWITCH gateway
strings (sofia/gateway/trunk-x-n/num) must be recognised too, or every
forward to a mobile goes out unbilled.
"""

from types import SimpleNamespace

from call_control.forward_handler import ForwardCallHandler
from call_control.fs_vars import VarsConnection


class StubSession:
    def __init__(self):
        self.statements = []

    def execute(self, sql, params=None):
        self.statements.append((str(sql), params))
        return SimpleNamespace(first=lambda: SimpleNamespace(
            status="active", balance=100, credit_limit=0, billing_type="prepaid"))

    def commit(self):
        pass


def _conn(dial_string):
    conn = VarsConnection({"Caller-Caller-ID-Number": "01711000000"})
    conn.local_vars.update({
        "FORWARD_FROM": "1001", "FORWARD_DEST": "8801812000000",
        "FORWARD_DIAL_STRING": dial_string, "FORWARD_SIP_ID": "5",
        "FORWARD_USER_ID": "9", "FORWARD_RESELLER_ID": "3",
    })
    return conn


async def test_freeswitch_trunk_forward_creates_billed_cdr():
    session = StubSession()
    conn = _conn("sofia/gateway/trunk-both-4/8801812000000")
    await ForwardCallHandler().handle(conn, session)
    inserts = [p for sql, p in session.statements if "INSERT INTO call_records" in sql]
    assert len(inserts) == 1
    assert inserts[0]["trunk_id"] == 4
    assert await conn.get_variable("FORWARD_CDR_UUID")


async def test_sip_forward_creates_no_cdr():
    session = StubSession()
    conn = _conn("user/1002@rswitch.local")
    await ForwardCallHandler().handle(conn, session)
    assert not [s for s, _ in session.statements if "INSERT" in s]
    assert await conn.get_variable("FORWARD_CDR_UUID") == ""
