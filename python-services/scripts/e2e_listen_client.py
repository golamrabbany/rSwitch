"""E2E helper (docker/sipp/run-e2e.sh scenario 13): listen to a live call like the browser.

    python scripts/e2e_listen_client.py <linked_id> [seconds]

Mints a super_admin listen token with the engine's LISTEN_TOKEN_SECRET, connects to
/ws/listen, and prints a JSON summary of what arrived.
"""

import asyncio
import base64
import hashlib
import hmac
import json
import sys
import time

import websockets

from shared.config import get_settings


def mint(linked_id: str, secret: str) -> str:
    claims = {"lid": linked_id, "uid": 1, "role": "super_admin", "exp": int(time.time()) + 60}
    msg = base64.urlsafe_b64encode(json.dumps(claims).encode()).rstrip(b"=").decode()
    sig = base64.urlsafe_b64encode(hmac.new(secret.encode(), msg.encode(), hashlib.sha256).digest()).rstrip(b"=").decode()
    return f"{msg}.{sig}"


async def main(linked_id: str, seconds: float) -> None:
    token = mint(linked_id, get_settings().listen_token_secret)
    out = {"json": [], "left": 0, "right": 0}
    async with websockets.connect(f"ws://127.0.0.1:8000/ws/listen?token={token}") as ws:
        end = time.time() + seconds
        while time.time() < end:
            try:
                msg = await asyncio.wait_for(ws.recv(), timeout=max(0.1, end - time.time()))
            except asyncio.TimeoutError:
                break
            if isinstance(msg, bytes):
                out["left" if msg[:1] == b"\x00" else "right"] += 1
            else:
                out["json"].append(json.loads(msg))
    print(json.dumps(out))


if __name__ == "__main__":
    asyncio.run(main(sys.argv[1], float(sys.argv[2]) if len(sys.argv) > 2 else 3.0))
