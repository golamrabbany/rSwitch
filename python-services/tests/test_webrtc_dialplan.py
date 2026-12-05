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
    assert len(conditions) == 1
    cond = conditions[0]
    assert cond.get("field") == "${listen_target_uuid}"
    assert cond.get("expression") == "^[0-9a-f-]{36}$"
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


def test_dtmf_is_disabled_before_eavesdrop_starts():
    apps = [(a.get("application"), a.get("data")) for a in _context().iter("action")]
    assert apps.index(("set", "eavesdrop_enable_dtmf=false")) < \
        [a for a, _ in apps].index("eavesdrop")


def test_uuid_condition_rejects_non_uuids():
    expr = "^[0-9a-f-]{36}$"
    assert re.search(expr, "0f8fad5b-d9cb-469f-a165-70867728950e")
    for bad in ("", "0f8fad5b-d9cb-469f-a165-70867728950", "sofia/gateway/x/1",
                "0f8fad5b-d9cb-469f-a165-70867728950e,x", "${uuid}"):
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
    # No gateways on this profile.
    assert not list(root.iter("gateway"))
