"""Mid-call kills (exhausted balance, blocked reseller) go out over ESL by
FreeSWITCH UUID. Metadata written before this change has only an Asterisk
channel name: skip it with a warning rather than kill the wrong call."""

import json
import logging
from contextlib import contextmanager
from types import SimpleNamespace

import pytest

from billing import credit_control, tasks


class FakeRedis:
    def __init__(self, items):
        self.items = {k: json.dumps(v) for k, v in items.items()}

    def scan_iter(self, match=None, count=None):
        return list(self.items)

    def get(self, key):
        return self.items.get(key)

    def delete(self, key):
        self.items.pop(key, None)


class Session:
    """users -> broke client 9 / prepaid reseller 3 with money; call_records -> nothing extra."""

    def execute(self, sql, params=None):
        q = str(sql)
        if "FROM users WHERE id = :uid" in q:
            return SimpleNamespace(first=lambda: SimpleNamespace(balance=0, credit_limit=0))
        if "FROM users WHERE id = :rid" in q:
            return SimpleNamespace(first=lambda: SimpleNamespace(
                balance=100, credit_limit=0, billing_type="prepaid", role="reseller"))
        return SimpleNamespace(fetchall=lambda: [], first=lambda: None)


@contextmanager
def fake_session():
    yield Session()


def call(uuid=None, **extra):
    c = {"user_id": 9, "reseller_id": 3, "billing_type": "prepaid", "rate_per_minute": 1.0,
         "channel": "sofia/internal/7770001@x", "start_time": 0}
    if uuid:
        c["uuid"] = uuid
    c.update(extra)
    return c


@pytest.fixture
def killed(monkeypatch):
    out = []

    def kill(uuids, cause="ALLOTTED_TIMEOUT"):
        out.extend(uuids)
        return len(uuids)

    monkeypatch.setattr(credit_control, "kill_calls", kill)
    monkeypatch.setattr(tasks, "kill_calls", kill)
    monkeypatch.setattr(credit_control, "get_session", fake_session)
    monkeypatch.setattr(tasks, "get_session", fake_session)
    return out


def test_exhausted_balance_kills_by_uuid(killed, monkeypatch):
    r = FakeRedis({"rswitch:active_call:c1": call("fs-uuid-1")})
    monkeypatch.setattr(credit_control.redis_lib, "from_url", lambda url: r)
    summary = credit_control.check_active_call_balances()
    assert killed == ["fs-uuid-1"]
    assert summary["disconnected"] == 1


def test_reseller_block_kills_by_uuid(killed, monkeypatch):
    r = FakeRedis({"rswitch:active_call:c1": call("fs-uuid-1"),
                   "rswitch:active_call:c2": call("fs-uuid-2", reseller_id=4)})
    monkeypatch.setattr(tasks.redis_lib, "from_url", lambda url: r)
    summary = tasks.hangup_reseller_calls(3)
    assert killed == ["fs-uuid-1"]
    assert summary["hung_up"] == 1 and summary["total_found"] == 1


def test_metadata_without_uuid_is_skipped_and_logged(killed, monkeypatch, caplog):
    # Separate stores: credit control deletes the key once it has decided.
    monkeypatch.setattr(credit_control.redis_lib, "from_url",
                        lambda url: FakeRedis({"rswitch:active_call:old": call(None)}))
    monkeypatch.setattr(tasks.redis_lib, "from_url",
                        lambda url: FakeRedis({"rswitch:active_call:old": call(None)}))
    with caplog.at_level(logging.WARNING):
        credit_control.check_active_call_balances()
        tasks.hangup_reseller_calls(3)
    assert killed == []
    assert sum("no FreeSWITCH uuid" in rec.getMessage() for rec in caplog.records) >= 2
