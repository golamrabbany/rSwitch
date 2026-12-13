"""
Regression guard for the celery dispatch `[Errno 111] Connection refused` bug.

main.py dispatches billing work via `rate_and_charge.delay()`. Those are
`@shared_task`s — they bind to whatever the *current* Celery app is at dispatch
time. If the api process never instantiates the configured app (celery_app.py),
the current app is Celery's library default whose broker is RabbitMQ
(`amqp://localhost:5672`), which isn't running here → every dispatch is refused
and silently falls back to synchronous in-process rating.

The fix is for main.py to `import celery_app` at startup (mirrors how the worker
is launched with `-A celery_app`). This test fails if that import is removed.
"""

import pathlib
import re

MAIN = pathlib.Path(__file__).resolve().parent.parent / "main.py"


def test_main_imports_celery_app():
    src = MAIN.read_text()
    assert re.search(r"^\s*import celery_app\b", src, re.MULTILINE), (
        "main.py must `import celery_app` so shared_task.delay() uses the "
        "configured redis broker instead of the RabbitMQ default"
    )


def test_main_keeps_references_to_its_background_tasks():
    # A bare asyncio.create_task() in main.py lets the task be garbage-collected.
    import pathlib, re
    src = (pathlib.Path(__file__).resolve().parents[1] / "main.py").read_text()
    assert not re.search(r"^\s*asyncio\.create_task\(", src, re.M), "use shared.background.spawn()"


def test_lifespan_uses_only_defined_names():
    # Startup/shutdown code only runs in a live process; a name left behind by a
    # refactor (e.g. `ami` after the AMI listener was removed) only fails at shutdown.
    import ast, builtins, pathlib
    tree = ast.parse((pathlib.Path(__file__).resolve().parents[1] / "main.py").read_text())
    module_names = set(dir(builtins))
    for node in tree.body:
        if isinstance(node, (ast.Import, ast.ImportFrom)):
            module_names.update((a.asname or a.name).split(".")[0] for a in node.names)
        elif isinstance(node, (ast.FunctionDef, ast.AsyncFunctionDef, ast.ClassDef)):
            module_names.add(node.name)
        elif isinstance(node, ast.Assign):
            module_names.update(t.id for t in node.targets if isinstance(t, ast.Name))
        elif isinstance(node, ast.AnnAssign) and isinstance(node.target, ast.Name):
            module_names.add(node.target.id)
    [fn] = [n for n in tree.body if isinstance(n, ast.AsyncFunctionDef) and n.name == "lifespan"]
    local = {a.arg for a in fn.args.args}
    for n in ast.walk(fn):
        if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Store):
            local.add(n.id)
        elif isinstance(n, (ast.Import, ast.ImportFrom)):
            local.update((a.asname or a.name).split(".")[0] for a in n.names)
        elif isinstance(n, ast.Global):
            local.update(n.names)
        elif isinstance(n, ast.ExceptHandler) and n.name:
            local.add(n.name)
        elif isinstance(n, (ast.FunctionDef, ast.AsyncFunctionDef, ast.Lambda)) and n is not fn:
            if not isinstance(n, ast.Lambda):
                local.add(n.name)
            local.update(x.arg for x in n.args.args)
    used = {n.id for n in ast.walk(fn) if isinstance(n, ast.Name) and isinstance(n.ctx, ast.Load)}
    assert used - local - module_names == set()


def test_worker_imports_every_module_beat_schedules():
    # autodiscover_tasks(["billing", ...]) only imports billing.tasks; the 30 s
    # credit-control safety net lives in billing.credit_control and was
    # "unregistered" in the worker, so it never ran.
    import pathlib, re
    src = (pathlib.Path(__file__).resolve().parents[1] / "celery_app.py").read_text()
    scheduled = set(re.findall(r'"task":\s*"([\w.]+)\.\w+"', src))
    imported = set(re.findall(r'"([\w.]+)"', src[src.index("imports"):])) if "imports" in src else set()
    autodiscovered = {f"{pkg}.tasks" for pkg in re.findall(r'"(\w+)"', src[src.index("autodiscover_tasks"):].split(")")[0])}
    assert scheduled - imported - autodiscovered == set()


def test_main_does_not_start_asterisk_code():
    # The engine talks only to FreeSWITCH: no AMI listener, AudioSocket server or
    # FastAGI server is started, and compose gives it no AMI credentials.
    import pathlib
    root = pathlib.Path(__file__).resolve().parents[2]
    main = (root / "python-services" / "main.py").read_text()
    for name in ("get_ami_listener", "AudioSocketServer(", "start_agi_server", "originate_chanspy"):
        assert name not in main, name
    compose = (root / "compose.yaml").read_text()
    api_block = compose[compose.index("    python-api:"):compose.index("    python-worker:")]
    assert "ASTERISK_AMI" not in api_block
