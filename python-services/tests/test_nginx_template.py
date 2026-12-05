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


def _block(conf: str, header: str) -> str:
    start = conf.index(header)
    depth, i = 0, conf.index("{", start)
    for j in range(i, len(conf)):
        depth += conf[j] == "{"
        depth -= conf[j] == "}"
        if depth == 0:
            return conf[start:j + 1]
    raise AssertionError("unbalanced block")


def test_listen_sip_requires_auth_request():
    conf = TEMPLATE.read_text()
    block = _block(conf, "location = /listen-sip {")
    assert "auth_request /internal/listen-sip-auth;" in block
    assert "proxy_set_header Upgrade $http_upgrade;" in block
    assert 'proxy_set_header Connection "upgrade";' in block
    assert "proxy_http_version 1.1;" in block
    assert "proxy_read_timeout 3600s;" in block
    assert "Sec-WebSocket-Protocol" not in block  # subprotocol `sip` must pass through untouched
    assert conf.index("location = /listen-sip {") < conf.index("location /ws/ {")


def test_listen_sip_auth_location_is_internal():
    conf = TEMPLATE.read_text()
    block = _block(conf, "location = /internal/listen-sip-auth {")
    assert re.search(r"^\s*internal;", block, re.M)
    assert "fastcgi_param REQUEST_URI /listen-sip-auth;" in block
    assert "fastcgi_pass_request_body off;" in block
    assert 'fastcgi_param CONTENT_LENGTH "";' in block
    assert "fastcgi_pass_request_headers off" not in block  # Cookie + Host must reach Laravel
    assert "fastcgi_cache" not in block
    assert conf.index("location = /internal/listen-sip-auth {") < conf.index("location /ws/ {")


def test_listen_sip_proxies_loopback_only():
    block = _block(TEMPLATE.read_text(), "location = /listen-sip {")
    assert "proxy_pass http://127.0.0.1:5066;" in block
