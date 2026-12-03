"""Security settings of the phones' Sofia profile.

Verified live 2026-11-08: without inbound-reg-force-matching-username, account
7770001's credentials could REGISTER as AOR 7770002 and so receive 7770002's
inbound calls. Asterisk's PJSIP registrar refused an AOR the authenticated
endpoint did not own.
"""

import re
from pathlib import Path

PROFILE = Path(__file__).resolve().parents[2] / "docker" / "freeswitch" / "conf" / "sip_profiles" / "internal.xml"


def param(name):
    m = re.search(rf'<param name="{name}" value="([^"]*)"/>', PROFILE.read_text())
    return m.group(1) if m else None


def test_registration_must_be_for_the_authenticated_account():
    assert param("inbound-reg-force-matching-username") == "true"


def test_calls_and_registrations_are_authenticated():
    assert param("auth-calls") == "true"
    assert param("accept-blind-reg") == "false"
    assert param("accept-blind-auth") == "false"
