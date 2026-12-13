"""Phone-to-phone calls ask FreeSWITCH whether the callee is registered.

Under Asterisk the handler read ps_contacts. FreeSWITCH never writes that table,
so the old query reported every phone as unregistered and every P2P call got the
wrong-number prompt. `sofia_contact` is FreeSWITCH's live answer.
"""

import asyncio

from call_control.outbound_handler import callee_registered


class FakeConn:
    def __init__(self, reply):
        self.reply = reply
        self.commands = []

    async def api(self, command):
        self.commands.append(command)
        return self.reply


def run(conn, ext="7770002"):
    return asyncio.run(callee_registered(conn, ext))


def test_registered_contact_is_true():
    assert run(FakeConn("sofia/internal/sip:7770002@172.18.0.9:5070")) is True


def test_not_registered_is_false():
    assert run(FakeConn("error/user_not_registered")) is False


def test_no_reply_is_false():
    # A closed socket returns "" -- treat as not registered, never as reachable.
    assert run(FakeConn("")) is False


def test_asks_the_internal_profile_in_the_switch_domain():
    conn = FakeConn("error/user_not_registered")
    run(conn)
    assert conn.commands == ["sofia_contact internal/7770002@rswitch.local"]


def test_unsafe_extension_is_not_sent():
    conn = FakeConn("sofia/internal/sip:x@1.2.3.4")
    assert run(conn, "7770002 x\nhangup") is False
    assert conn.commands == []
