"""Print FreeSWITCH's mod_xml_curl directory requests for wl- users, as sent on the wire.

Run in the engine's network namespace (docker run --net container:<python-api>) by
docker/sipp/run-webrtc-listen.sh: proves which sip_profile and domain FreeSWITCH
put in the lookup, without adding logging to the engine. Runs for argv[1] seconds.
"""
import re
import socket
import sys
import time
from urllib.parse import parse_qs

ETH_P_ALL = 0x0003
sock = socket.socket(socket.AF_PACKET, socket.SOCK_RAW, socket.ntohs(ETH_P_ALL))
sock.settimeout(1.0)
streams: dict[tuple, bytes] = {}
seen = set()
end = time.time() + float(sys.argv[1] if len(sys.argv) > 1 else 300)

while time.time() < end:
    try:
        frame = sock.recv(65535)
    except socket.timeout:
        continue
    if frame[12:14] != b"\x08\x00":
        continue
    ip = frame[14:]
    if ip[9] != 6:
        continue
    ihl = (ip[0] & 0x0F) * 4
    tcp = ip[ihl:]
    src, dst = int.from_bytes(tcp[0:2], "big"), int.from_bytes(tcp[2:4], "big")
    if dst != 8000:
        continue
    payload = tcp[(tcp[12] >> 4) * 4:]
    if not payload:
        continue
    key = (ip[12:16], src)
    if payload.startswith(b"POST "):
        streams[key] = b""
    streams[key] = (streams.get(key, b"") + payload)[-20000:]
    buf = streams[key]
    head, sep, body = buf.partition(b"\r\n\r\n")
    m = re.search(rb"Content-Length: *(\d+)", head, re.I)
    if not sep or not m or len(body) < int(m.group(1)):
        continue
    form = {k: v[0] for k, v in parse_qs(body[: int(m.group(1))].decode(errors="replace")).items()}
    streams.pop(key, None)
    if form.get("section") == "directory" and form.get("user", "").startswith("wl-"):
        line = " ".join(f"{k}={form.get(k, '')}" for k in ("user", "domain", "sip_profile", "action", "purpose"))
        if line not in seen:
            seen.add(line)
            print("DIRECTORY " + line, flush=True)
