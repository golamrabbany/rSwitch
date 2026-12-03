"""Phone registrations from FreeSWITCH sofia::register / unregister / expire.

FreeSWITCH fires sofia::register on EVERY re-REGISTER (RG: ~4,002 phones every
60-300 s). Asterisk's ContactStatus fired only on transitions, and
sip_accounts.last_registered_at was written only then. Keep it that way.
"""

from pathlib import Path

import pytest

from call_control.esl_protocol import _parse_block
from monitoring.fs_monitor import FsMonitor

FIX = Path(__file__).parent / "fixtures" / "fs_events"
CONTACT_KEYS = {"ip", "uri", "user_agent", "registered_at", "status"}


class FakeWs:
    def __init__(self):
        self.sent = []

    async def send_json(self, msg):
        self.sent.append(msg)


def reg_events():
    return [_parse_block(p.read_text()) for p in sorted((FIX / "registration").glob("*.txt"))]


@pytest.fixture
def mon():
    writes = []
    m = FsMonitor(trunk_lookup=lambda ip: None, client_lookup=lambda s: "", cli_lookup=lambda u, l: None,
                  registration_writer=lambda user, ip: writes.append((user, ip)))
    ws = FakeWs()
    m.register_client(ws)
    return m, ws, writes


async def test_first_register_writes_db_and_broadcasts(mon):
    m, ws, writes = mon
    register, _, _ = reg_events()
    await m.handle_event(register)
    assert writes == [("7770001", "172.18.0.9")]
    assert ws.sent == [{"type": "sip_registered", "username": "7770001", "ip": "172.18.0.9",
                        "user_agent": "unknown"}]
    contact = m.get_registered_contacts()["7770001"]
    assert set(contact) == CONTACT_KEYS
    assert contact["ip"] == "172.18.0.9" and contact["status"] == "Avail"


async def test_reregister_same_ip_is_silent(mon):
    m, ws, writes = mon
    register, reregister, _ = reg_events()
    await m.handle_event(register)
    first_seen = m.get_registered_contacts()["7770001"]["registered_at"]
    await m.handle_event(reregister)
    assert len(writes) == 1
    assert len(ws.sent) == 1
    assert m.get_registered_contacts()["7770001"]["registered_at"] >= first_seen


async def test_ip_change_writes_and_broadcasts(mon):
    m, ws, writes = mon
    register, reregister, _ = reg_events()
    await m.handle_event(register)
    moved = dict(reregister, **{"network-ip": "10.1.2.3"})
    await m.handle_event(moved)
    assert writes == [("7770001", "172.18.0.9"), ("7770001", "10.1.2.3")]
    assert [x["type"] for x in ws.sent] == ["sip_registered", "sip_registered"]


@pytest.mark.parametrize("subclass", ["sofia::unregister", "sofia::expire"])
async def test_unregister_and_expire_remove(mon, subclass):
    m, ws, _ = mon
    register, _, unregister = reg_events()
    await m.handle_event(register)
    await m.handle_event(dict(unregister, **{"Event-Subclass": subclass}))
    assert "7770001" not in m.get_registered_contacts()
    assert ws.sent[-1] == {"type": "sip_unregistered", "username": "7770001"}


async def test_unregister_of_unknown_phone_is_silent(mon):
    m, ws, _ = mon
    _, _, unregister = reg_events()
    await m.handle_event(unregister)
    assert ws.sent == []


# Bootstrap and periodic re-sync read Sofia's own table (`sofia xmlstatus profile
# internal reg`), NOT `show registrations`: the core table keeps a phone after
# `flush_inbound_reg` (seen live), and a flush sends no unregister event.

async def test_bootstrap_from_sofia_xmlstatus(mon):
    m, ws, writes = mon
    m.load_registrations((FIX / "sofia_reg_one.xml").read_text())
    contact = m.get_registered_contacts()["7770001"]
    assert contact["ip"] == "172.18.0.9"
    assert contact["uri"] == "sip:7770001@172.18.0.9:5070"
    # Bootstrap is the state we already had before a reconnect: no DB writes.
    assert writes == [] and ws.sent == []
    # ...so a re-REGISTER afterwards is still a non-transition.
    _, reregister, _ = reg_events()
    await m.handle_event(reregister)
    assert writes == [] and ws.sent == []


async def test_resync_drops_flushed_phones(mon):
    m, ws, writes = mon
    m.load_registrations((FIX / "sofia_reg_one.xml").read_text())
    await m.resync_registrations((FIX / "sofia_reg_empty.xml").read_text())
    assert m.get_registered_contacts() == {}
    assert ws.sent == [{"type": "sip_unregistered", "username": "7770001"}]


async def test_resync_adds_a_missed_registration_as_a_transition(mon):
    m, ws, writes = mon
    await m.resync_registrations((FIX / "sofia_reg_one.xml").read_text())
    assert writes == [("7770001", "172.18.0.9")]
    assert ws.sent[0]["type"] == "sip_registered"


async def test_resync_with_no_change_is_silent(mon):
    m, ws, writes = mon
    m.load_registrations((FIX / "sofia_reg_one.xml").read_text())
    await m.resync_registrations((FIX / "sofia_reg_one.xml").read_text())
    assert writes == [] and ws.sent == []


def test_unreadable_registration_list_keeps_state(mon):
    m, _, _ = mon
    m.load_registrations((FIX / "sofia_reg_one.xml").read_text())
    m.load_registrations("not xml")
    assert "7770001" in m.get_registered_contacts()
    m.load_registrations((FIX / "sofia_reg_empty.xml").read_text())
    assert m.get_registered_contacts() == {}


# --- phone-controlled fields can't add or alter registrations -------------------
# Verified live: FreeSWITCH XML-escapes the agent, so a hostile User-Agent stays
# text. Usernames and IPs are also validated before they are believed.

def test_hostile_user_agent_adds_nothing(mon):
    m, _, _ = mon
    m.load_registrations((FIX / "sofia_reg_hostile_agent.xml").read_text())
    assert set(m.get_registered_contacts()) == {"7770001"}
    assert m.get_registered_contacts()["7770001"]["ip"] == "172.18.0.9"


def test_malformed_username_or_ip_is_dropped(mon):
    m, _, _ = mon
    m.load_registrations((FIX / "sofia_reg_malformed.xml").read_text())
    assert m.get_registered_contacts() == {}
