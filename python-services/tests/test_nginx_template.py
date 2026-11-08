"""The public nginx config must not proxy FreeSWITCH's audio-stream endpoint."""

import re
from pathlib import Path

TEMPLATE = Path(__file__).resolve().parents[2] / "installer" / "templates" / "nginx.conf.template"


def test_fs_audio_endpoint_is_refused_before_the_ws_proxy():
    conf = TEMPLATE.read_text()
    deny = conf.index("location /ws/fs-audio/")
    assert deny < conf.index("location /ws/ {")
    block = conf[deny:conf.index("}", deny)]
    assert re.search(r"return 403;|deny all;", block)
