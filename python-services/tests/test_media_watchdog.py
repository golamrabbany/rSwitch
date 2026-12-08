"""Media watchdog: hang up answered calls where one side has (almost) stopped sending audio.

FreeSWITCH's rtp-timeout-sec only fires after 120 s with ZERO packets. RG's
dialler leaves abandoned calls open and sends a trickle (583 packets in 116 min =
0.08/s on 8 Dec 2026), which keeps resetting that timer: calls ran 104-236 min of
dead air. A real call carries ~50 packets/s on each side.
"""

import json

import pytest

from monitoring import media_watchdog as wd

A, B = "aaaaaaaa-0000-0000-0000-000000000001", "bbbbbbbb-0000-0000-0000-000000000001"


class FakeFs:
    """Answers the ESL commands the watchdog sends; counters grow at a set rate."""

    def __init__(self):
        self.now = 1000.0
        self.calls = []          # rows of `show calls as json`
        self.pps = {}            # uuid -> packets/s received on that leg
        self.base = {}           # uuid -> (t0, count0)
        self.stats_refreshed = {}
        self.killed = []
        self.batches = 0

    def add_call(self, a=A, b=B, a_pps=50, b_pps=50, state="ACTIVE", b_state="ACTIVE",
                 a_name="sofia/internal/09603519000@10.113.1.1", b_name="sofia/external/8801700000000"):
        self.calls.append({"uuid": a, "b_uuid": b, "callstate": state, "b_callstate": b_state,
                           "name": a_name, "b_name": b_name, "cid_num": "09603519000",
                           "dest": "01700000000", "created_epoch": str(int(self.now))})
        for u, p in ((a, a_pps), (b, b_pps)):
            self.pps[u] = p
            self.base[u] = (self.now, 0)

    def set_rate(self, uuid, pps):
        self.base[uuid] = (self.now, self._count(uuid))
        self.pps[uuid] = pps

    def _count(self, uuid):
        t0, c0 = self.base[uuid]
        return int(c0 + (self.now - t0) * self.pps[uuid])

    def batch(self, commands):
        self.batches += 1
        out = []
        for cmd in commands:
            parts = cmd.split()
            if cmd == "show calls as json":
                out.append(json.dumps({"row_count": len(self.calls), "rows": self.calls or None}))
            elif parts[0] == "uuid_set_media_stats":
                ok = parts[1] in self.pps
                if ok:
                    self.stats_refreshed[parts[1]] = self._count(parts[1])
                out.append("+OK:\n" if ok else f"-ERR No such channel {parts[1]}!\n")
            elif parts[0] == "uuid_getvar":
                u = parts[1]
                out.append(f"{self.stats_refreshed[u]}\n" if u in self.stats_refreshed else "_undef_\n")
            elif parts[0] == "uuid_kill":
                self.killed.append((parts[1], parts[2]))
                self.calls = [c for c in self.calls if parts[1] not in (c["uuid"], c["b_uuid"])]
                out.append("+OK\n")
            else:
                raise AssertionError(f"unexpected command {cmd!r}")
        return out


def run(fs, watchdog, minutes, step=60):
    for _ in range(int(minutes * 60 / step)):
        fs.now += step
        watchdog.tick(fs.now)


@pytest.fixture
def fs():
    return FakeFs()


def make(fs, enforce=True, **kw):
    return wd.MediaWatchdog(fs, enforce=enforce, **kw)


# --- what counts as hung --------------------------------------------------------

def test_dialler_trickle_on_caller_side_is_cut_after_the_window(fs):
    fs.add_call(a_pps=0.08)  # 8 Dec 2026: 583 packets in 116 min
    w = make(fs)
    run(fs, w, 4)
    assert fs.killed == []                   # not yet a full 5-minute window
    run(fs, w, 2)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


def test_silent_callee_side_also_cuts_the_call_by_its_dialled_leg(fs):
    fs.add_call(b_pps=0)
    w = make(fs)
    run(fs, w, 6)
    # The dialled (B) leg is hung up: the engine's CDR takes the dialled leg's cause
    # first (last_bridge_hangup_cause), so the CDR records MEDIA_TIMEOUT.
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


def test_normal_conversation_is_never_cut(fs):
    fs.add_call(a_pps=50, b_pps=50)
    w = make(fs)
    run(fs, w, 130)
    assert fs.killed == []


@pytest.mark.parametrize("pps,cut", [(0, True), (1.9, True), (2.1, False), (25, False)])
def test_threshold_is_two_packets_per_second(fs, pps, cut):
    fs.add_call(a_pps=pps)
    w = make(fs)
    run(fs, w, 6)
    assert bool(fs.killed) is cut


def test_a_pause_shorter_than_the_window_is_not_cut(fs):
    fs.add_call()
    w = make(fs)
    run(fs, w, 3)
    fs.set_rate(A, 0)      # caller goes quiet for 4 minutes...
    run(fs, w, 4)
    fs.set_rate(A, 50)     # ...then talks again
    run(fs, w, 10)
    assert fs.killed == []


def test_quiet_then_hung_for_a_full_window_is_cut(fs):
    fs.add_call()
    w = make(fs)
    run(fs, w, 10)
    fs.set_rate(A, 0.1)
    run(fs, w, 4)
    assert fs.killed == []
    run(fs, w, 2)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


# --- calls the watchdog must leave alone ------------------------------------------

@pytest.mark.parametrize("state,b_state", [("HELD", "ACTIVE"), ("ACTIVE", "HELD"),
                                           ("RINGING", "ACTIVE"), ("EARLY", "EARLY")])
def test_held_or_unanswered_calls_are_skipped(fs, state, b_state):
    # On hold nobody sends audio by design (rtp-hold-timeout-sec handles holds).
    fs.add_call(a_pps=0, b_pps=0, state=state, b_state=b_state)
    w = make(fs)
    run(fs, w, 10)
    assert fs.killed == []


def test_hold_resets_the_window(fs):
    fs.add_call(a_pps=0)
    w = make(fs)
    run(fs, w, 4)
    fs.calls[0]["callstate"] = "HELD"
    run(fs, w, 3)
    fs.calls[0]["callstate"] = "ACTIVE"
    run(fs, w, 4)
    assert fs.killed == []     # only 4 minutes of silence since the hold ended
    run(fs, w, 2)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


@pytest.mark.parametrize("a_name,b_name", [
    ("sofia/webrtc/wl-0123456789abcdef@127.0.0.1", "sofia/internal/x"),  # live listener: receive-only
    ("loopback/9664-a", "sofia/external/1"),
])
def test_non_sip_or_listener_legs_are_skipped(fs, a_name, b_name):
    fs.add_call(a_pps=0, b_pps=0, a_name=a_name, b_name=b_name)
    w = make(fs)
    run(fs, w, 10)
    assert fs.killed == []


def test_unbridged_rows_are_skipped(fs):
    fs.add_call(a_pps=0)
    fs.calls[0]["b_uuid"] = ""
    w = make(fs)
    run(fs, w, 10)
    assert fs.killed == []


def test_unreadable_counter_is_not_treated_as_silence(fs):
    fs.add_call(a_pps=0)
    w = make(fs)
    real = fs.batch
    fs.batch = lambda cmds: ["-ERR oops\n" if c.startswith("uuid_getvar") else r
                             for c, r in zip(cmds, real(cmds))]
    run(fs, w, 10)
    assert fs.killed == []


def test_counter_going_backwards_restarts_the_window(fs):
    fs.add_call(a_pps=1)
    w = make(fs)
    run(fs, w, 4)
    fs.base[A] = (fs.now, 0)  # a re-INVITE / new RTP session restarts the counter at 0
    run(fs, w, 4)
    assert fs.killed == []    # the window restarted at the reset
    run(fs, w, 2)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


# --- modes, bookkeeping, failures ----------------------------------------------------

def test_log_only_mode_reports_but_never_kills(fs, caplog):
    fs.add_call(a_pps=0.08)
    w = make(fs, enforce=False)
    with caplog.at_level("WARNING"):
        run(fs, w, 6)
    assert fs.killed == []
    assert "WOULD CUT" in caplog.text and B in caplog.text and "caller" in caplog.text
    # ...and reports the same call once, not every minute.
    run(fs, w, 5)
    assert caplog.text.count("WOULD CUT") == 1


def test_each_hung_call_is_cut_once(fs):
    fs.add_call(a_pps=0)
    w = make(fs)
    run(fs, w, 20)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


def test_ended_calls_are_forgotten(fs):
    fs.add_call(a_pps=50)
    w = make(fs)
    run(fs, w, 3)
    fs.calls = []
    run(fs, w, 1)
    assert w.tracked() == 0


def test_one_tick_uses_few_esl_connections(fs):
    for i in range(70):
        fs.add_call(a=f"a{i:035d}", b=f"b{i:035d}")
    w = make(fs)
    fs.now += 60
    w.tick(fs.now)
    assert fs.batches <= 3


def test_freeswitch_unreachable_does_not_stop_the_loop(fs, caplog):
    fs.add_call(a_pps=0)
    w = make(fs)

    def down(_):
        raise ConnectionRefusedError("refused")
    real, fs.batch = fs.batch, down
    with caplog.at_level("ERROR"):
        fs.now += 60
        w.safe_tick(fs.now)
    assert "refused" in caplog.text
    fs.batch = real
    run(fs, w, 7)
    assert fs.killed == [(B, "MEDIA_TIMEOUT")]


def test_defaults_match_the_agreed_rule():
    assert (wd.DEFAULT_WINDOW, wd.DEFAULT_MIN_PPS, wd.DEFAULT_INTERVAL) == (300, 2.0, 60)
