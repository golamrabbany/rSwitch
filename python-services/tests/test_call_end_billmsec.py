"""The CDR keeps FreeSWITCH's millisecond talk time for exact trunk costing.

billsec stays whole seconds rounded DOWN (what the customer is billed on);
billmsec is stored alongside so trunk cost can round UP like the carrier.
"""

import sys
import types
from types import SimpleNamespace

import pytest

from call_control.call_end_handler import CallEndHandler
from call_control.fs_vars import VarsConnection


class Db:
    def __init__(self):
        self.params = []

    def execute(self, sql, params=None):
        q = str(sql)
        if q.lstrip().startswith("SELECT"):
            return SimpleNamespace(first=lambda: SimpleNamespace(
                id=42, call_flow="sip_to_trunk", status="in_progress", disposition="ANSWERED"))
        if "UPDATE call_records" in q:
            self.params.append((q, dict(params or {})))
            return SimpleNamespace(rowcount=1)
        return SimpleNamespace(rowcount=0, first=lambda: None)

    def commit(self):
        pass

    def rollback(self):
        pass


@pytest.fixture(autouse=True)
def no_billing(monkeypatch):
    fake = types.ModuleType("billing.tasks")
    fake.rate_and_charge = SimpleNamespace(delay=lambda cdr_id: None)
    monkeypatch.setitem(sys.modules, "billing.tasks", fake)
    import call_control.call_end_handler as ceh
    monkeypatch.setattr(ceh.redis_lib, "from_url", lambda url: SimpleNamespace(delete=lambda k: None))


def call(disposition, billmsec):
    return VarsConnection({
        "variable_CDR_UUID": "u1", "variable_originate_disposition": disposition,
        "variable_billmsec": billmsec, "variable_duration": "40",
        "variable_hangup_cause": "NORMAL_CLEARING",
    })


async def test_answered_call_stores_billmsec_and_floored_billsec():
    db = Db()
    await CallEndHandler().handle(call("SUCCESS", "30500"), db)
    sql, p = db.params[0]
    assert "billmsec = :billmsec" in sql
    assert p["billmsec"] == 30500
    assert p["billsec"] == 30          # customer billing: still rounded down


async def test_unanswered_call_stores_no_billmsec():
    db = Db()
    await CallEndHandler().handle(call("NO_ANSWER", "0"), db)
    assert db.params[0][1]["billmsec"] is None
