"""The WebRTC listen path: a loopback-only sofia profile whose only dialplan is eavesdrop.

The browser of a super admin gets one-time SIP credentials and dials in over a
WebSocket. Whatever it dials, the only thing it may do is listen to the call it
was given: no bridge, transfer, gateway or originate, and no DTMF control of the
eavesdrop (whisper/barge)."""

import os
import re
import subprocess
import xml.etree.ElementTree as ET
from pathlib import Path

CONF = Path(__file__).resolve().parents[2] / "docker" / "freeswitch" / "conf"
PROFILE = CONF / "sip_profiles" / "webrtc.xml"
DIALPLAN = CONF / "dialplan" / "webrtc-listen.xml"

UUID_RE = "^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$"
ALLOWED_APPS = {"limit", "set", "answer", "eavesdrop", "hangup"}
FORBIDDEN = ("sofia/", "gateway", "bridge", "transfer", "execute_extension",
             "originate", "socket", "lua", "javascript", "python", "system")


def _params(path):
    return {p.get("name"): p.get("value") for p in ET.parse(path).getroot().iter("param")}


def _context():
    contexts = ET.parse(DIALPLAN).getroot().findall("context")
    assert [c.get("name") for c in contexts] == ["webrtc-listen"]
    return contexts[0]


def _actions(context):
    return [a for tag in ("action", "anti-action") for a in context.iter(tag)]


def test_context_has_only_eavesdrop_path():
    context = _context()
    actions = _actions(context)
    assert actions
    assert {a.get("application") for a in actions} <= ALLOWED_APPS
    for a in actions:
        text = f'{a.get("application")} {a.get("data") or ""}'.lower()
        for word in FORBIDDEN:
            assert word not in text, f"forbidden {word!r} in {text!r}"
    # Nothing in the whole file may name a dial path, comments aside.
    raw = re.sub(r"<!--.*?-->", "", DIALPLAN.read_text(), flags=re.S).lower()
    for word in FORBIDDEN:
        assert word not in raw, f"forbidden {word!r} in webrtc-listen.xml"


def test_listen_extension_is_exactly_the_agreed_sequence():
    extensions = _context().findall("extension")
    assert len(extensions) == 1
    conditions = extensions[0].findall("condition")
    assert len(conditions) == 2
    # 1. A strict UUID, checked before anything expands it.
    shape = conditions[0]
    assert shape.get("field") == "${listen_target_uuid}"
    assert shape.get("expression") == UUID_RE
    assert shape.get("break") in (None, "on-false")
    assert shape.findall("action") == []
    assert [(a.get("application"), a.get("data")) for a in shape.findall("anti-action")] == [
        ("hangup", "CALL_REJECTED"),
    ]
    # 2. The target call still exists, else hang up without answering (spec section 2).
    cond = conditions[1]
    assert cond.get("field") == "${uuid_exists(${listen_target_uuid})}"
    assert cond.get("expression") == "^true$"
    assert [(a.get("application"), a.get("data")) for a in cond.findall("action")] == [
        ("limit", "hash webrtc_listen global 5 !USER_BUSY"),
        ("set", "eavesdrop_enable_dtmf=false"),
        ("answer", None),
        ("eavesdrop", "${listen_target_uuid}"),
        ("hangup", None),
    ]
    assert [(a.get("application"), a.get("data")) for a in cond.findall("anti-action")] == [
        ("hangup", "CALL_REJECTED"),
    ]


def test_an_ended_target_is_refused_before_answer():
    """Conditions are evaluated while the dialplan is hunted, before any action runs:
    a target that no longer exists is hung up without answer (and takes no limit slot)."""
    conditions = _context().find("extension").findall("condition")
    exists = [c for c in conditions if "uuid_exists" in (c.get("field") or "")]
    assert len(exists) == 1
    assert conditions.index(exists[0]) > 0  # only after the strict UUID check
    assert "answer" not in [a.get("application") for a in exists[0].findall("anti-action")]
    assert all(c.get("break") in (None, "on-false") for c in conditions)


def test_dtmf_is_disabled_before_eavesdrop_starts():
    apps = [(a.get("application"), a.get("data")) for a in _context().iter("action")]
    assert apps.index(("set", "eavesdrop_enable_dtmf=false")) < \
        [a for a, _ in apps].index("eavesdrop")


def test_uuid_condition_rejects_non_uuids():
    expr = _context().find("extension/condition").get("expression")
    assert re.search(expr, "0f8fad5b-d9cb-469f-a165-70867728950e")
    for bad in ("", "0f8fad5b-d9cb-469f-a165-70867728950", "sofia/gateway/x/1",
                "0f8fad5b-d9cb-469f-a165-70867728950e,x", "${uuid}",
                "------------------------------------", "0f8fad5bd9cb-469f-a165-70867728950e-",
                "0F8FAD5B-D9CB-469F-A165-70867728950E"):
        assert not re.search(expr, bad)


def test_profile_binds_loopback_by_default():
    """vars.xml sets webrtc_ws_ip from FS_WEBRTC_WS_IP, falling back to 127.0.0.1
    when it is unset: RG's env file has no such line, so the WebSocket stays on
    loopback (reached only through nginx)."""
    sets = [p.get("data") for p in ET.parse(CONF / "vars.xml").getroot()
            if p.get("cmd") in ("set", "exec-set") and (p.get("data") or "").startswith("webrtc_ws_ip=")]
    assert len(sets) == 1
    cmd = sets[0].split("=", 1)[1]
    env = {k: v for k, v in os.environ.items() if k != "FS_WEBRTC_WS_IP"}
    # exec-set runs the command through /bin/sh (popen); do the same here.
    out = subprocess.run(["/bin/sh", "-c", cmd], env=env, capture_output=True, text=True).stdout
    assert out.strip() == "127.0.0.1"
    env["FS_WEBRTC_WS_IP"] = "0.0.0.0"
    out = subprocess.run(["/bin/sh", "-c", cmd], env=env, capture_output=True, text=True).stdout
    assert out.strip() == "0.0.0.0"

    params = _params(PROFILE)
    assert params["sip-ip"] == "127.0.0.1"
    assert params["sip-port"] == "5070"
    assert params["ws-binding"] == "$${webrtc_ws_ip}:5066"
    assert "wss-binding" not in params  # TLS ends at nginx


def test_profile_context_is_webrtc_listen():
    root = ET.parse(PROFILE).getroot()
    assert root.tag == "profile" and root.get("name") == "webrtc"
    params = _params(PROFILE)
    assert params["context"] == "webrtc-listen"
    assert params["dialplan"] == "XML"
    assert params["auth-calls"] == "true"
    assert params["accept-blind-auth"] == "false"
    assert params["accept-blind-reg"] == "false"
    assert params["disable-register"] == "true"
    assert params["disable-transfer"] == "true"
    assert params["inbound-codec-prefs"] == "PCMU,PCMA"
    assert params["rtp-ip"] == "$${internal_sip_ip}"
    assert params["ext-rtp-ip"] == "$${internal_sip_ip}"
    # A listener sends no audio; an RTP timeout would hang it up.
    assert params.get("rtp-timeout-sec", "0") == "0"
    # Session timers instead: a refresh over a dead WebSocket fails and frees the
    # listener's limit slot.
    assert params["enable-timer"] == "true"
    assert params["session-timeout"] == "120"
    # No gateways on this profile.
    assert not list(root.iter("gateway"))


def test_profile_authenticates_only_in_the_listen_domain():
    """FreeSWITCH caches directory users by user@domain, not by profile. The webrtc
    profile challenges with, and forces every lookup into, listen.<domain>, so a
    phone account cached from the internal profile can never authenticate here."""
    sets = dict(p.get("data").split("=", 1) for p in ET.parse(CONF / "vars.xml").getroot()
                if p.get("cmd") == "set" and "=" in (p.get("data") or ""))
    assert sets["webrtc_listen_domain"] == "listen.$${domain}"
    params = _params(PROFILE)
    assert params["challenge-realm"] == "$${webrtc_listen_domain}"
    assert params["force-register-domain"] == "$${webrtc_listen_domain}"
    assert params["force-register-db-domain"] == "$${webrtc_listen_domain}"


def test_profile_accepts_the_pages_loopback_placeholder_candidate():
    """Without STUN (and without a microphone grant) the browser offers only mDNS
    .local host candidates, which FreeSWITCH 1.10 drops, answering 488. The Active
    Calls page swaps them for 127.0.0.1 (listenSdpForFreeswitch); the profile must
    accept that, and the media then latches to the browser's real ICE source.
    Proven end to end by docker/sipp/run-webrtc-listen.sh."""
    acls = [p.get("value") for p in ET.parse(PROFILE).getroot().iter("param")
            if p.get("name") == "apply-candidate-acl"]
    assert acls == ["wan.auto", "localnet.auto", "loopback.auto"]


def test_profile_clocks_rtp_so_eavesdrop_is_not_paced_by_a_silent_browser():
    """The browser listens only and sends no RTP. eavesdrop writes one frame per read
    of the listener channel; without an RTP timer that read waits out a 1 s poll, so
    the listener got one 20 ms packet per second. Found by docker/sipp/run-webrtc-listen.sh."""
    assert _params(PROFILE).get("rtp-timer-name") == "soft"
