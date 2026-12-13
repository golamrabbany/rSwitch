"""A CDR is finalised -- and billed -- once.

Since Plan 2 a CDR can be finalised by the call's own flow, by the leg listener
(caller hung up after an engine restart) or by the hash sweep (hung up while the
engine was down). The old UPDATE reset status to 'in_progress' unconditionally,
defeating charge_call's only idempotency guard (status == 'charged'): a second
finalisation re-queued billing and charged the call twice.
"""

import sys
import types
from types import SimpleNamespace

import pytest

from call_control.call_end_handler import CallEndHandler
from call_control.fs_vars import VarsConnection


class Db:
    """One CDR row; UPDATE ... AND call_end IS NULL only succeeds once."""

    def __init__(self):
        self.call_end = None
        self.updates = []

    def execute(self, sql, params=None):
        q = str(sql)
        if q.lstrip().startswith("SELECT"):
            return SimpleNamespace(first=lambda: SimpleNamespace(
                id=42, call_flow="sip_to_trunk", status="in_progress", disposition="ANSWERED"))
        if "UPDATE call_records" in q:
            self.updates.append(q)
            guarded = "call_end IS NULL" in q
            if guarded and self.call_end is not None:
                return SimpleNamespace(rowcount=0)
            self.call_end = "now"
            return SimpleNamespace(rowcount=1)
        return SimpleNamespace(rowcount=0, first=lambda: None)

    def commit(self):
        pass

    def rollback(self):
        pass


@pytest.fixture
def billed(monkeypatch):
    queued = []
    fake = types.ModuleType("billing.tasks")
    fake.rate_and_charge = SimpleNamespace(delay=lambda cdr_id: queued.append(cdr_id))
    monkeypatch.setitem(sys.modules, "billing.tasks", fake)
    import call_control.call_end_handler as ceh
    monkeypatch.setattr(ceh.redis_lib, "from_url", lambda url: SimpleNamespace(delete=lambda k: None))
    return queued


def answered_call():
    return VarsConnection({
        "variable_CDR_UUID": "u1", "variable_originate_disposition": "SUCCESS",
        "variable_billmsec": "30500", "variable_duration": "33",
        "variable_hangup_cause": "NORMAL_CLEARING",
    })


async def test_second_finalisation_does_not_bill_again(billed):
    db = Db()
    await CallEndHandler().handle(answered_call(), db)
    await CallEndHandler().handle(answered_call(), db)
    assert billed == [42]


async def test_update_is_guarded_on_call_end(billed):
    db = Db()
    await CallEndHandler().handle(answered_call(), db)
    assert "call_end IS NULL" in db.updates[0]
