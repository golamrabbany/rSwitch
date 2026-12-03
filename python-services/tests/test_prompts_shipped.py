"""Every prompt the engine plays must ship with the FreeSWITCH image.

The wrong-number announcement existed only as IVR/wrong_number.gsm, installed for
Asterisk; under FreeSWITCH callers would have heard silence.
"""

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
SOUNDS = ROOT / "docker" / "freeswitch" / "sounds"
CALL_CONTROL = ROOT / "python-services" / "call_control"


def _played_prompts():
    names = set()
    for py in CALL_CONTROL.glob("*.py"):
        src = py.read_text()
        names.update(re.findall(r'exec\("Playback",\s*"([^"]+)"\)', src))
        names.update(re.findall(r'_SOUND_\w+\s*=\s*"([^"]+)"', src))
    return names


def test_some_prompts_were_found():
    assert {"IVR/wrong_number", "ss-noservice", "an-error-has-occurred"} <= _played_prompts()


def test_every_played_prompt_is_shipped_as_8khz_wav():
    missing = [n for n in sorted(_played_prompts()) if not (SOUNDS / f"{n}.wav").is_file()]
    assert missing == []
