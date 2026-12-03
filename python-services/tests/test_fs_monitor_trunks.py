"""Trunk availability from FreeSWITCH gateways (replaces PJSIP qualify status).

A trunk is unavailable only when its gateway is reported DOWN. With ping=0 (as
Asterisk's qualify_frequency=0) that never happens on RG, matching today.
sofia::gateway_state was not captured live (no pinging): the header shape is
FreeSWITCH's documented one (Gateway, State, Ping-Status).
"""

from pathlib import Path

from monitoring.fs_monitor import FsMonitor

FIX = Path(__file__).parent / "fixtures" / "fs_events"


def mon():
    return FsMonitor(trunk_lookup=lambda ip: None, client_lookup=lambda s: "",
                     cli_lookup=lambda u, l: None, registration_writer=lambda u, i: None)


def gw_event(name, state="NOREG", ping="UP"):
    return {"Event-Name": "CUSTOM", "Event-Subclass": "sofia::gateway_state",
            "Gateway": name, "State": state, "Ping-Status": ping}


async def test_gateway_down_makes_trunk_unavailable():
    m = mon()
    await m.handle_event(gw_event("trunk-both-4", ping="DOWN"))
    assert m.is_trunk_available("trunk-both-4") is False
    assert m.get_trunk_status_map()["trunk-both-4"] == "Unreachable"
    await m.handle_event(gw_event("trunk-both-4", ping="UP"))
    assert m.is_trunk_available("trunk-both-4") is True


async def test_unknown_trunk_is_available():
    assert mon().is_trunk_available("trunk-both-99") is True


async def test_registration_failure_alone_does_not_mark_down():
    # State is registration state (FAIL_WAIT etc.); only ping status means "unreachable".
    m = mon()
    await m.handle_event(gw_event("trunk-both-4", state="FAIL_WAIT", ping=""))
    assert m.is_trunk_available("trunk-both-4") is True


def test_bootstrap_from_xmlstatus():
    m = mon()
    m.load_gateways((FIX / "sofia_xmlstatus_gateway.xml").read_text())
    assert m.get_trunk_status_map() == {"trunk-both-46": "Avail", "trunk-both-45": "Avail"}


def test_bootstrap_down_gateway_and_garbage():
    m = mon()
    m.load_gateways("<gateways><gateway><name>trunk-both-7</name><status>DOWN</status></gateway></gateways>")
    assert m.is_trunk_available("trunk-both-7") is False
    m.load_gateways("not xml at all")          # unreadable: keep what we had
    assert m.is_trunk_available("trunk-both-7") is False
    m.load_gateways("<gateways>\n</gateways>")  # FreeSWITCH's reply when there are none
    assert m.get_trunk_status_map() == {}
