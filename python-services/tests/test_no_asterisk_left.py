"""Asterisk is gone: nothing imports its protocol code and nothing starts it.

FreeSWITCH replaced Asterisk outright (no parallel run), so a leftover AGI/AMI
import is dead code at best and, at worst, a path that silently does nothing.
"""

import re
from pathlib import Path

PY_ROOT = Path(__file__).resolve().parents[1]
REPO = PY_ROOT.parent
GONE_MODULES = ("agi_protocol", "agi_server", "ami_listener", "audiosocket_protocol", "panoramisk")
_IMPORT = re.compile(r"^\s*(?:from|import)\s+([\w.]+)", re.MULTILINE)


def _python_sources():
    for path in PY_ROOT.rglob("*.py"):
        rel = path.relative_to(PY_ROOT).parts
        if rel[0] in ("venv", ".venv") or rel[:2] == ("tests", "fixtures"):
            continue
        if path.name == Path(__file__).name:
            continue
        yield path


def test_no_python_file_imports_asterisk_modules():
    offenders = []
    for path in _python_sources():
        for module in _IMPORT.findall(path.read_text(encoding="utf-8")):
            if any(part in GONE_MODULES for part in module.split(".")):
                offenders.append(f"{path.relative_to(PY_ROOT)}: {module}")
    assert offenders == []


def test_asterisk_python_modules_are_deleted():
    for rel in ("call_control/agi_server.py", "call_control/agi_protocol.py",
                "monitoring/ami_listener.py", "shared/audiosocket_protocol.py"):
        assert not (PY_ROOT / rel).exists(), rel


def test_panoramisk_is_not_a_dependency():
    reqs = (PY_ROOT / "requirements.txt").read_text()
    assert "panoramisk" not in reqs.lower()


def test_compose_has_no_asterisk_service():
    compose = (REPO / "compose.yaml").read_text()
    assert not re.search(r"^\s{4}asterisk:\s*$", compose, re.MULTILINE)


def test_laravel_has_no_ami_or_asterisk_config():
    services = (REPO / "config" / "services.php").read_text()
    assert "'ami'" not in services
    assert "'asterisk'" not in services


def test_asterisk_docker_and_agi_service_dirs_are_gone():
    assert not (REPO / "docker" / "asterisk").exists()
    assert not (REPO / "app" / "Services" / "Agi").exists()


def test_settings_ignore_stale_env_keys():
    # pydantic-settings 2.x rejects unknown .env keys by default (extra_forbidden)
    # and the engine would refuse to start. Servers migrated from Asterisk still
    # carry ASTERISK_AMI_* in python-services/.env, so stale keys must be ignored.
    from shared.config import Settings
    assert getattr(Settings.Config, "extra", None) == "ignore"
    for gone in ("asterisk_ami_host", "asterisk_ami_port", "asterisk_ami_user", "asterisk_ami_secret"):
        assert gone not in Settings.__dict__ and gone not in getattr(Settings, "__annotations__", {})


def test_no_engine_code_reads_asterisk_realtime_tables():
    # FreeSWITCH never writes ps_* (Asterisk realtime): a query on them silently
    # returns nothing -- the P2P check once read ps_contacts and called every
    # phone unregistered.
    sql = re.compile(r"\b(?:FROM|JOIN|INTO|UPDATE)\s+ps_\w+", re.IGNORECASE)
    offenders = [str(p.relative_to(PY_ROOT)) for p in _python_sources()
                 if p.parts[-2] != "tests" and sql.search(p.read_text(encoding="utf-8"))]
    assert offenders == []


def test_worker_supervisor_does_not_run_the_agi_server():
    conf = (REPO / "docker" / "supervisor" / "supervisord.conf").read_text()
    assert "agi:serve" not in conf
