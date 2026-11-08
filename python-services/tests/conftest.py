import os
import sys
import types

# Make the engine package importable as `shared.*`, `monitoring.*`, etc.
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

# panoramisk and pydantic_settings are not installed in the local/CI unit-test
# environment (they pull in heavy / native deps). The pure-logic units under
# test don't need a real AMI connection or env loading, so stub the modules
# before any test imports `monitoring.ami_listener` or `shared.config`. Loaded
# here in conftest so it applies to every test regardless of collection order.
if "panoramisk" not in sys.modules:
    _panoramisk = types.ModuleType("panoramisk")
    _panoramisk.Manager = object  # only referenced as a type hint
    sys.modules["panoramisk"] = _panoramisk

if "pydantic_settings" not in sys.modules:
    _ps = types.ModuleType("pydantic_settings")

    class _BaseSettings:
        """Minimal stand-in: apply class-level defaults, ignore env/dotenv."""

        def __init__(self, **kwargs):
            for name, default in type(self).__dict__.items():
                if (
                    not name.startswith("_")
                    and not callable(default)
                    and not isinstance(default, (classmethod, staticmethod, property))
                ):
                    setattr(self, name, default)
            for k, v in kwargs.items():
                setattr(self, k, v)

    _ps.BaseSettings = _BaseSettings
    sys.modules["pydantic_settings"] = _ps

# celery is not installed in the unit-test environment either. The task modules
# only need @shared_task to leave the function callable.
if "celery" not in sys.modules:
    _celery = types.ModuleType("celery")

    def _shared_task(*args, **kwargs):
        if args and callable(args[0]) and not kwargs:
            return args[0]
        return lambda fn: fn

    _celery.shared_task = _shared_task

    class _Conf(dict):
        def __getattr__(self, name):
            return self.get(name)

        def __setattr__(self, name, value):
            self[name] = value

    class _Celery:
        """Enough of celery.Celery for celery_app.py to import and @app.task to work."""

        def __init__(self, *args, **kwargs):
            self.conf = _Conf()

        def task(self, *args, **kwargs):
            return _shared_task(*args, **kwargs)

        def autodiscover_tasks(self, *args, **kwargs):
            pass

        def config_from_object(self, *args, **kwargs):
            pass

    _celery.Celery = _Celery
    _schedules = types.ModuleType("celery.schedules")
    _schedules.crontab = lambda *a, **k: ("crontab", a, k)
    _celery.schedules = _schedules
    sys.modules["celery.schedules"] = _schedules
    sys.modules["celery"] = _celery
