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
