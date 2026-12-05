import base64
import hashlib
import hmac
import json
import re
from types import SimpleNamespace

import pytest

from monitoring import webrtc_listen as wl

SECRET = "s3cret"


class FakeRedis:
    def __init__(self):
        self.store = {}
        self.ttl = {}
        self.calls = []

    def set(self, k, v, ex=None):
        self.calls.append(("set", k))
        self.store[k] = v
        self.ttl[k] = ex

    def getdel(self, k):
        self.calls.append(("getdel", k))
        return self.store.pop(k, None)


def make_token(lid="L1", uid=7, role="super_admin", exp=2_000_000_000, secret=SECRET):
    msg = base64.urlsafe_b64encode(
        json.dumps({"lid": lid, "uid": uid, "role": role, "exp": exp}).encode()
    ).rstrip(b"=").decode()
    sig = base64.urlsafe_b64encode(
        hmac.new(secret.encode(), msg.encode(), hashlib.sha256).digest()
    ).rstrip(b"=").decode()
    return f"{msg}.{sig}"


class FakeMonitor:
    def __init__(self, legs):
        self.legs = legs

    def get_call_legs(self, lid):
        return self.legs


def test_mint_stores_with_60s_ttl():
    r = FakeRedis()
    cred = wl.mint_credential(r, 7, "uuid-1", "L1")
    assert re.fullmatch(r"wl-[0-9a-f]{16}", cred["user"])
    assert re.fullmatch(r"[0-9a-f]{64}", cred["password"])
    key = wl.KEY_PREFIX + cred["user"]
    assert r.ttl[key] == 60
    assert json.loads(r.store[key]) == {
        "password": cred["password"], "target_uuid": "uuid-1", "admin_id": 7, "linked_id": "L1",
    }


def test_take_is_single_use():
    r = FakeRedis()
    cred = wl.mint_credential(r, 7, "uuid-1", "L1")
    first = wl.take_credential(r, cred["user"])
    assert first["target_uuid"] == "uuid-1"
    assert first["password"] == cred["password"]
    assert wl.take_credential(r, cred["user"]) is None


def test_take_rejects_non_wl_user():
    r = FakeRedis()
    assert wl.take_credential(r, "7770001") is None
    assert wl.take_credential(r, "wl-ZZZZ") is None
    assert r.calls == []


def test_take_malformed_value_is_none():
    r = FakeRedis()
    r.store[wl.KEY_PREFIX + "wl-0123456789abcdef"] = "not json"
    assert wl.take_credential(r, "wl-0123456789abcdef") is None


def _issue(token, legs):
    r = FakeRedis()
    status, body = wl.issue_credential(
        token, secret=SECRET, now=1_900_000_000, monitor=FakeMonitor(legs), r=r, domain="fs.example",
    )
    return status, body, r


def test_issue_rejects_bad_token():
    status, _, r = _issue(make_token(secret="wrong"), (SimpleNamespace(unique_id="u"), None))
    assert status == 401 and r.store == {}


def test_issue_call_ended():
    for legs in (None, (None, None)):
        status, body, r = _issue(make_token(), legs)
        assert (status, body) == (404, {"error": "call_ended"})
        assert r.store == {}


def test_issue_mints_for_caller_leg():
    status, body, r = _issue(make_token(), (SimpleNamespace(unique_id="caller-uuid"), None))
    assert status == 200 and body["domain"] == "listen.fs.example"
    stored = json.loads(r.store[wl.KEY_PREFIX + body["user"]])
    assert stored["target_uuid"] == "caller-uuid"
    assert stored["admin_id"] == 7 and stored["linked_id"] == "L1"


def test_http_endpoint(monkeypatch):
    pytest.importorskip("fastapi")
    pytest.importorskip("httpx")
    from fastapi.testclient import TestClient
    import main

    r = FakeRedis()
    monkeypatch.setattr(main, "get_redis", lambda: r)
    monkeypatch.setattr(main, "get_monitor", lambda: FakeMonitor((SimpleNamespace(unique_id="cu"), None)))
    monkeypatch.setattr(main, "get_settings", lambda: SimpleNamespace(listen_token_secret=SECRET, fs_domain="d"))
    c = TestClient(main.app)
    assert c.post("/api/webrtc-listen/credential", json={"token": "bad"}).status_code == 401
    resp = c.post("/api/webrtc-listen/credential", json={"token": make_token(exp=4_000_000_000)})
    assert resp.status_code == 200
    assert resp.json()["domain"] == "listen.d"
    assert json.loads(r.store[wl.KEY_PREFIX + resp.json()["user"]])["target_uuid"] == "cu"
