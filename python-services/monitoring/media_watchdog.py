"""Hang up answered calls where one side has (almost) stopped sending audio.

FreeSWITCH's rtp-timeout-sec only fires after 120 s with ZERO packets. RG's
dialler leaves abandoned calls open and sends a trickle (583 packets in 116 min =
0.08/s, 8 Dec 2026), which keeps resetting that timer: calls ran 104-236 min of
billed dead air. A real call carries ~50 packets/s on each side.

Every `interval` seconds the watchdog refreshes the live RTP counters of both legs
of every answered, bridged SIP call (`uuid_set_media_stats`) and hangs the call up
when either leg received
fewer than `min_pps` packets per second over the last `window` seconds. It hangs
up the dialled (B) leg with cause MEDIA_TIMEOUT: the engine's CDR takes the dialled
leg's cause first (last_bridge_hangup_cause), so the CDR records why.
Held, ringing and unbridged calls and live-listen (webrtc) legs are left alone.

Runs on its own, next to FreeSWITCH, so no engine or switch restart is needed:

    python -m monitoring.media_watchdog            # log only: "WOULD CUT ..."
    python -m monitoring.media_watchdog --enforce  # hang up
"""

import argparse
import json
import logging
import os
import time
from collections import deque

DEFAULT_WINDOW = 300     # seconds of near-silence before a call is cut
DEFAULT_MIN_PPS = 2.0    # packets/s; a real call carries ~50
DEFAULT_INTERVAL = 60    # seconds between checks
CAUSE = "MEDIA_TIMEOUT"

logger = logging.getLogger("media_watchdog")


def _watchable(call: dict) -> bool:
    """An answered, bridged SIP call that is not on hold and is not a live listener."""
    if not call.get("b_uuid") or not call.get("uuid"):
        return False
    if call.get("callstate") != "ACTIVE" or call.get("b_callstate") != "ACTIVE":
        return False
    for name in (call.get("name") or "", call.get("b_name") or ""):
        if not name.startswith("sofia/") or name.startswith("sofia/webrtc/"):
            return False
    return True


class MediaWatchdog:
    def __init__(self, esl, enforce: bool = False, window: int = DEFAULT_WINDOW,
                 min_pps: float = DEFAULT_MIN_PPS):
        self.esl, self.enforce, self.window, self.min_pps = esl, enforce, window, min_pps
        self._samples: dict[str, deque] = {}   # leg uuid -> (time, packets received)
        self._handled: set[str] = set()        # dialled-leg uuids already cut/reported

    def tracked(self) -> int:
        return len(self._samples)

    def safe_tick(self, now: float) -> None:
        try:
            self.tick(now)
        except Exception as e:  # FreeSWITCH restarting, ESL refused: try again next tick
            logger.error(f"media watchdog tick failed: {e}")

    def tick(self, now: float) -> None:
        reply = self.esl.batch(["show calls as json"])[0]
        rows = json.loads(reply).get("rows") or []
        calls = [c for c in rows if _watchable(c)]

        legs, commands = [], []
        for c in calls:
            for side, uuid in (("caller", c["uuid"]), ("callee", c["b_uuid"])):
                legs.append((c, side, uuid))
                commands += [f"uuid_set_media_stats {uuid}",
                             f"uuid_getvar {uuid} rtp_audio_in_packet_count"]
        replies = self.esl.batch(commands) if commands else []

        live, hung = set(), []
        for i, (c, side, uuid) in enumerate(legs):
            refreshed, raw = replies[2 * i], replies[2 * i + 1].strip()
            if not refreshed.startswith("+OK") or not raw.isdigit():
                self._samples.pop(uuid, None)   # unreadable is not silence
                continue
            live.add(uuid)
            rate = self._observe(uuid, now, int(raw))
            if rate is not None and rate < self.min_pps:
                hung.append((c, side, rate))

        # Ended, held or unreadable legs start a fresh window next time they are seen.
        for uuid in [u for u in self._samples if u not in live]:
            del self._samples[uuid]
        self._handled &= {c["b_uuid"] for c in calls}

        kills = []
        for c, side, rate in hung:
            b = c["b_uuid"]
            if b in self._handled:
                continue
            self._handled.add(b)
            what = (f"{b}: {side} side sent {rate:.2f} packets/s for {self.window}s "
                    f"(caller {c.get('cid_num', '')} -> {c.get('dest', '')})")
            if self.enforce:
                kills.append(f"uuid_kill {b} {CAUSE}")
                logger.warning(f"CUT {what}")
            else:
                logger.warning(f"WOULD CUT {what}")
        if kills:
            for cmd, r in zip(kills, self.esl.batch(kills)):
                if not r.startswith("+OK"):
                    logger.info(f"{cmd}: {r.strip()}")

    def _observe(self, uuid: str, now: float, count: int):
        """Record a sample; return packets/s over the last full window, or None."""
        dq = self._samples.setdefault(uuid, deque())
        if dq and count < dq[-1][1]:
            dq.clear()   # new RTP session (re-INVITE): the counter restarted
        dq.append((now, count))
        # Keep the newest sample at or before the window start as the baseline.
        while len(dq) >= 2 and dq[1][0] <= now - self.window:
            dq.popleft()
        t0, c0 = dq[0]
        if now - t0 < self.window:
            return None
        return (count - c0) / (now - t0)


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    p.add_argument("--enforce", action="store_true",
                   default=os.environ.get("MEDIA_WATCHDOG_ENFORCE") == "1",
                   help="hang calls up (default: log what would be cut)")
    p.add_argument("--window", type=int, default=DEFAULT_WINDOW)
    p.add_argument("--min-pps", type=float, default=DEFAULT_MIN_PPS)
    p.add_argument("--interval", type=int, default=DEFAULT_INTERVAL)
    p.add_argument("--run-for", type=int, default=0, help="stop after N seconds (tests)")
    a = p.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

    from shared.esl_api import from_settings
    w = MediaWatchdog(from_settings(), enforce=a.enforce, window=a.window, min_pps=a.min_pps)
    logger.info(f"media watchdog started: {'ENFORCE' if a.enforce else 'log only'}, "
                f"cut below {a.min_pps} packets/s over {a.window}s, check every {a.interval}s")
    end = time.time() + a.run_for if a.run_for else None
    while end is None or time.time() < end:
        w.safe_tick(time.time())
        time.sleep(a.interval)


if __name__ == "__main__":
    main()
