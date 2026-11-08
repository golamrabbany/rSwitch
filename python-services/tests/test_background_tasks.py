"""Background tasks must survive garbage collection.

asyncio keeps only weak references to tasks. main.py started the call server,
the trunk-leg listener and the Laravel event listener with a bare
asyncio.create_task(); the leg listener was garbage-collected mid-run
("Task was destroyed but it is pending!") and trunk RTP stats silently stopped.
"""

import asyncio
import gc
import logging

from shared.background import running, spawn


async def test_spawned_task_survives_gc_until_done():
    gate = asyncio.Event()

    async def worker():
        await gate.wait()
        return "done"

    spawn(worker(), name="worker")
    gc.collect()
    await asyncio.sleep(0)
    [task] = [t for t in running() if t.get_name() == "worker"]
    assert not task.done()
    gate.set()
    assert await task == "done"
    await asyncio.sleep(0)
    assert task not in running()


async def test_a_task_that_dies_is_logged(caplog):
    async def boom():
        raise RuntimeError("listener crashed")

    with caplog.at_level(logging.ERROR):
        task = spawn(boom(), name="boom")
        await asyncio.sleep(0.01)
    assert task.done()
    assert any("boom" in r.getMessage() and "listener crashed" in r.getMessage() for r in caplog.records)
