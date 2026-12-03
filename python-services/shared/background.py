"""Start long-running asyncio tasks that cannot silently disappear.

asyncio keeps only weak references to tasks: a task nobody holds can be
garbage-collected mid-run ("Task was destroyed but it is pending!"), with no
error anywhere. That is how the trunk-leg RTP listener vanished after its first
event. spawn() holds a strong reference until the task ends, and logs any task
that ends with an exception, so a dead listener is loud, not silent.
"""

import asyncio
import logging
from typing import Coroutine

logger = logging.getLogger(__name__)

_tasks: set[asyncio.Task] = set()


def spawn(coro: Coroutine, *, name: str) -> asyncio.Task:
    task = asyncio.create_task(coro, name=name)
    _tasks.add(task)
    task.add_done_callback(_finished)
    return task


def running() -> set[asyncio.Task]:
    return set(_tasks)


def _finished(task: asyncio.Task) -> None:
    _tasks.discard(task)
    if task.cancelled():
        return
    exc = task.exception()
    if exc is not None:
        logger.error(f"background task {task.get_name()} died: {exc!r}", exc_info=exc)
