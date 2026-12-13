"""Carrier CDRs vs ours after the FreeSWITCH cutover.

Before cutover the carrier billed exactly our billsec + 1 s on 89 % of calls
(the calibration behind cost_basis.py's +1, commit e4583ed). On FreeSWITCH trunk
cost rounds billmsec up instead; this tool checks the carrier bills exactly the
seconds we accrue on (share_basis_match), which is billsec + 1 for older rows.
"""

import json
from datetime import datetime, timedelta
from pathlib import Path

from scripts.reconcile_carrier import (
    CarrierCall,
    OurCall,
    load_carrier_csv,
    match_calls,
    summarise,
)

FIX = Path(__file__).parent / "fixtures" / "carrier_cdrs_sample.csv"
T0 = datetime(2026, 11, 20, 2, 0, 0)


def ours(callee, sec, billsec, cid=None):
    return OurCall(id=cid or sec, callee=callee, start=T0 + timedelta(seconds=sec), billsec=billsec)


def theirs(callee, sec, billsec):
    return CarrierCall(callee=callee, start=T0 + timedelta(seconds=sec), billsec=billsec)


def matched(pairs):
    return [(p.ours.id, p.theirs.start) for p in pairs if p.ours and p.theirs]


def test_matches_within_tolerance_and_nearest_first():
    # Two carrier records for the same number: 4 s and 1 s away. The nearer wins;
    # the farther is left over. One 9 s away is outside the 5 s tolerance.
    pairs = match_calls(
        [ours("8801711000001", 100, 30, cid=1), ours("8801711000002", 200, 30, cid=2)],
        [theirs("8801711000001", 104, 31), theirs("8801711000001", 101, 31),
         theirs("8801711000002", 209, 31)],
    )
    assert matched(pairs) == [(1, T0 + timedelta(seconds=101))]
    s = summarise(pairs)
    assert (s["matched"], s["only_ours"], s["only_carrier"]) == (1, 1, 2)


def test_each_call_used_once():
    # Two of our calls a second apart, one carrier record: only one may claim it.
    pairs = match_calls(
        [ours("8801711000001", 100, 30, cid=1), ours("8801711000001", 101, 30, cid=2)],
        [theirs("8801711000001", 101, 31)],
    )
    assert matched(pairs) == [(2, T0 + timedelta(seconds=101))]
    assert summarise(pairs)["only_ours"] == 1


def test_msisdn_normalised_before_matching():
    pairs = match_calls([ours("01711000001", 100, 30)], [theirs("8801711000001", 100, 31)])
    assert summarise(pairs)["matched"] == 1


def test_carrier_clock_offset_is_applied():
    # The carrier's switch clock ran ~70 s slow before (2026-07 dispute).
    pairs = match_calls([ours("8801711000001", 100, 30)], [theirs("8801711000001", 30, 31)],
                        offset_s=-70)
    assert summarise(pairs)["matched"] == 1


def test_histogram_and_plus_one_share():
    calls = load_carrier_csv(FIX)
    assert len(calls) == 10 and calls[0].billsec == 31
    our_calls = [OurCall(id=i, callee=c.callee, start=c.start, billsec=c.billsec - (1 if i < 9 else 0))
                 for i, c in enumerate(calls)]
    s = summarise(match_calls(our_calls, calls))
    assert s["diff_histogram"] == {"1": 9, "0": 1}
    assert s["share_plus_one"] == 0.9
    assert s["minutes_carrier"] == round(sum(c.billsec for c in calls) / 60, 2)
    assert s["minutes_ours"] == round((sum(c.billsec for c in calls) - 9) / 60, 2)
    json.dumps(s)  # printable as the CLI's JSON


def test_unmatched_reported_both_sides():
    pairs = match_calls([ours("8801711000001", 100, 30)], [theirs("8801711000009", 100, 31)])
    s = summarise(pairs)
    assert (s["matched"], s["only_ours"], s["only_carrier"]) == (0, 1, 1)
    assert s["share_plus_one"] == 0.0


def test_mnp_routed_carrier_number_matches_ours():
    # On RG's trunk the carrier sees the MNP form (880 + route code + national).
    pairs = match_calls([ours("01714101351", 100, 30)], [theirs("880711714101351", 100, 31)])
    assert summarise(pairs)["matched"] == 1


def test_pass_needs_most_of_our_calls_matched():
    from scripts.reconcile_carrier import verdict
    # One perfect +1 pair out of ten of our calls: the share is meaningless.
    our_calls = [ours(f"88017110000{i:02d}", 100 + i * 60, 30, cid=i) for i in range(10)]
    s = summarise(match_calls(our_calls, [theirs("8801711000000", 100, 31)]))
    assert s["share_plus_one"] == 1.0 and s["match_rate"] == 0.1
    assert verdict(s) is False
    good = summarise(match_calls(our_calls, [theirs(c.callee, (c.start - T0).seconds, 31) for c in our_calls]))
    assert good["match_rate"] == 1.0 and verdict(good) is True


# --- FreeSWITCH: compare against our trunk-cost basis, not billsec + 1 ---------
# Trunk cost now rounds billmsec up (cost_basis.trunk_billable_seconds). The check
# that matters is whether the carrier bills exactly that basis; for Asterisk-era
# rows (billmsec None) the basis is still billsec + 1, so nothing changes there.

from scripts.reconcile_carrier import verdict


def fs(callee, sec, billmsec, cid=None):
    return OurCall(id=cid or sec, callee=callee, start=T0 + timedelta(seconds=sec),
                   billsec=billmsec // 1000, billmsec=billmsec)


def test_freeswitch_calls_match_on_the_rounded_up_basis():
    # 30.4 s -> basis 31; 30.0 s -> basis 30 (no +1). The carrier billed both exactly.
    pairs = match_calls([fs("8801711000001", 100, 30400, 1), fs("8801711000002", 200, 30000, 2)],
                        [theirs("8801711000001", 100, 31), theirs("8801711000002", 200, 30)])
    s = summarise(pairs)
    assert s["share_basis_match"] == 1.0
    assert s["share_plus_one"] == 0.5          # still reported, no longer the rule
    assert verdict(s)


def test_asterisk_rows_keep_the_plus_one_rule():
    pairs = match_calls([ours("8801711000001", 100, 30)], [theirs("8801711000001", 100, 31)])
    assert summarise(pairs)["share_basis_match"] == 1.0


def test_basis_mismatch_fails_the_verdict():
    pairs = match_calls([fs("8801711000001", 100, 30000)], [theirs("8801711000001", 100, 31)])
    s = summarise(pairs)
    assert s["share_basis_match"] == 0.0
    assert not verdict(s)


def test_our_trunk_minutes_are_reported():
    pairs = match_calls([fs("8801711000001", 100, 59001)], [theirs("8801711000001", 100, 60)])
    assert summarise(pairs)["minutes_trunk_basis"] == 1.0
