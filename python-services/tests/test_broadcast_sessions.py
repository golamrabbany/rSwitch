"""Broadcast Celery tasks must get a real DB session.

shared.database.get_session() is a context manager; broadcast/tasks.py called it
as a plain function (`session = get_session()`), so every broadcast task --
dispatch, scheduled check, stuck-number sweep -- died at its first query
("'_GeneratorContextManager' object has no attribute 'execute'"). Found by the
Plan 3 e2e run.
"""

from types import SimpleNamespace

from broadcast import tasks


class Session:
    def __init__(self):
        self.sql, self.closed = [], False

    def execute(self, sql, params=None):
        self.sql.append(str(sql))
        return SimpleNamespace(rowcount=0, first=lambda: None, fetchall=lambda: [])

    def commit(self):
        pass

    def rollback(self):
        pass

    def close(self):
        self.closed = True


def test_sweep_runs_its_query_and_closes(monkeypatch):
    s = Session()
    monkeypatch.setattr(tasks, "get_sync_session_factory", lambda: (lambda: s))
    tasks.cleanup_stuck_broadcast_numbers()
    assert any("No answer after retries" in q for q in s.sql)
    assert s.closed


def test_scheduled_check_runs_its_query(monkeypatch):
    s = Session()
    monkeypatch.setattr(tasks, "get_sync_session_factory", lambda: (lambda: s))
    tasks.check_scheduled_broadcasts()
    assert s.sql



class SnapshotSession(Session):
    """Like MySQL REPEATABLE READ: a query sees the state as of the transaction's
    first read until the transaction ends (commit/rollback)."""

    def __init__(self, live):
        super().__init__()
        self.live, self.snapshot = live, None

    def execute(self, sql, params=None):
        if self.snapshot is None:
            self.snapshot = self.live["active"]
        n = self.snapshot
        return SimpleNamespace(first=lambda: SimpleNamespace(cnt=n))

    def commit(self):
        self.snapshot = None

    def rollback(self):
        self.snapshot = None

    def expire_all(self):
        pass  # clears the ORM cache only; the DB snapshot is unchanged


def test_wait_for_completion_sees_numbers_finish(monkeypatch):
    live = {"active": 1}
    s = SnapshotSession(live)
    sleeps = []

    def fake_sleep(sec):
        sleeps.append(sec)
        live["active"] = 0          # the handler marks the number completed meanwhile

    monkeypatch.setattr(tasks.time, "sleep", fake_sleep)
    tasks._wait_for_completion(s, broadcast_id=9, timeout=30)
    assert len(sleeps) == 1         # saw the change on the next poll, not after 10 minutes


class RecordingSession:
    def __init__(self):
        self.sql = []
        self.commits = 0

    def execute(self, stmt, params=None):
        self.sql.append((" ".join(str(stmt).split()), params or {}))

    def commit(self):
        self.commits += 1


def test_one_unsafe_number_fails_only_that_number(monkeypatch):
    # A number the dial-string guard refuses used to escape to the task's outer
    # except, which marked the WHOLE broadcast failed with the rest still pending.
    from types import SimpleNamespace
    s = RecordingSession()
    number = SimpleNamespace(id=11, phone_number="880+1714101351")
    route = SimpleNamespace(remove_prefix=None, add_prefix=None, direction="both", tid=4)
    called = []
    monkeypatch.setattr(tasks, "_originate", lambda *a: called.append(a) or True)
    assert tasks._dial_number(s, object(), number, SimpleNamespace(id=9), route, None) is False
    assert called == []
    failed = [p for q, p in s.sql if "status = 'failed'" in q]
    assert failed and failed[0]["id"] == 11
    assert failed[0]["reason"] == "Invalid number"
    assert any("failed_count = failed_count + 1" in q for q, _ in s.sql)
    assert s.commits >= 1


def test_good_number_is_queued(monkeypatch):
    from types import SimpleNamespace
    s = RecordingSession()
    number = SimpleNamespace(id=12, phone_number="8801714101351")
    route = SimpleNamespace(remove_prefix=None, add_prefix=None, direction="both", tid=4)
    monkeypatch.setattr(tasks, "_originate", lambda *a: True)
    assert tasks._dial_number(s, object(), number, SimpleNamespace(id=9), route, None) is True
    assert any("status = 'queued'" in q for q, _ in s.sql)
