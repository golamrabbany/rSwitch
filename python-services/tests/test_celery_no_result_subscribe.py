"""The engine's Celery app must not track task results.

With a Redis result backend, Celery's send_task calls backend.on_task_call() for
every task whose result is not ignored, which SUBSCRIBEs the sender to the task's
result channel over a blocking redis-py socket. The engine sends
rate_and_charge once per answered call from its single asyncio loop and never
reads a result (no AsyncResult anywhere), so under load that subscribe froze
every call in progress for ~110 s: local SIPp step test at 20 calls/s, 5 Dec
2026, py-spy showed the loop in PubSub.subscribe <- RedisBackend.on_task_call
<- Task.delay for the whole freeze.

celery is stubbed in the unit-test environment (conftest.py), so this checks the
setting; the behaviour was checked against real Celery in the engine container.
"""

from celery_app import app


def test_task_results_are_not_tracked():
    assert app.conf.task_ignore_result is True
