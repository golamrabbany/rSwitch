"""Reconcile the carrier's CDRs with ours, call by call (FreeSWITCH cutover check).

Before the cutover the carrier billed exactly our billsec + 1 s on 89 % of calls:
Asterisk truncates talk time down, the carrier rounds up, and cost_basis.py adds
the +1 (commit e4583ed). FreeSWITCH stores billmsec and trunk cost rounds it up
instead, so the check is against that basis (billsec + 1 for Asterisk-era rows):

    PASS  match_rate >= 0.9            (most of our answered calls are in the carrier's file)
          and share_basis_match >= 0.85 (the carrier billed exactly our trunk-cost seconds)
    else  look at diff_histogram (carrier minus our billsec) before changing
          cost_basis.py -- a decision for a person, not this tool.

Usage (on the server, from python-services/ with the venv):

    venv/bin/python scripts/reconcile_carrier.py --carrier carrier.csv \\
        --from "2026-11-20 00:00:00" --to "2026-11-21 00:00:00" [--trunk 4] [--offset -70]

The carrier CSV needs a header with `callee`, `start` (YYYY-MM-DD HH:MM:SS, in the
carrier's clock) and `billsec`. `--offset` is the carrier clock minus ours in
seconds (their switch ran ~70 s slow in the 2026-07 dispute); it is subtracted
from carrier times before matching. Our side is the answered CDRs (billsec > 0)
of that window and trunk, always bounded by call_start (partitioned table).
Prints the summary as JSON.
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import sys
from collections import Counter
from dataclasses import dataclass
from datetime import datetime, timedelta
from typing import Optional

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from billing.cost_basis import trunk_billable_seconds  # noqa: E402
from billing.number_format import apply_bd_mnp, normalize_bd_msisdn  # noqa: E402

PASS_SHARE = 0.85
# The share only means something when most of our answered calls were found in
# the carrier's file; below this the run proves nothing (wrong window, format, MNP).
PASS_MATCH_RATE = 0.9


def _key(number: str) -> str:
    """Matching key: the MNP dialing form for BD mobiles (what the carrier sees
    on an MNP route, e.g. 880711714101351), the normalised number otherwise."""
    return apply_bd_mnp(normalize_bd_msisdn(number or ""))
_TS = "%Y-%m-%d %H:%M:%S"


@dataclass(frozen=True)
class CarrierCall:
    callee: str
    start: datetime
    billsec: int


@dataclass(frozen=True)
class OurCall:
    id: int
    callee: str
    start: datetime
    billsec: int
    billmsec: Optional[int] = None   # FreeSWITCH-era rows; None before the cutover

    @property
    def trunk_basis(self) -> int:
        """The seconds we accrue trunk cost on (what the carrier should bill)."""
        return trunk_billable_seconds(self.billsec, self.billsec, self.billmsec)


@dataclass(frozen=True)
class Pair:
    ours: Optional[OurCall]
    theirs: Optional[CarrierCall]


def load_carrier_csv(path) -> list[CarrierCall]:
    with open(path, newline="", encoding="utf-8-sig") as f:
        return [
            CarrierCall(callee=row["callee"].strip(),
                        start=datetime.strptime(row["start"].strip(), _TS),
                        billsec=int(float(row["billsec"])))
            for row in csv.DictReader(f)
            if row.get("callee", "").strip()
        ]


def match_calls(ours: list[OurCall], theirs: list[CarrierCall], tolerance_s: int = 5,
                offset_s: int = 0) -> list[Pair]:
    """Pair calls with the same normalised callee whose starts are within
    `tolerance_s` (after removing the carrier clock offset). Closest pairs are
    taken first and each call is used once; the rest are returned unpaired."""
    shift = timedelta(seconds=offset_s)
    by_callee: dict[str, list[int]] = {}
    for j, c in enumerate(theirs):
        by_callee.setdefault(_key(c.callee), []).append(j)

    candidates = []  # (gap seconds, our index, their index)
    for i, o in enumerate(ours):
        for j in by_callee.get(_key(o.callee), []):
            gap = abs(((theirs[j].start - shift) - o.start).total_seconds())
            if gap <= tolerance_s:
                candidates.append((gap, i, j))

    used_ours, used_theirs, pairs = set(), set(), []
    for _, i, j in sorted(candidates):
        if i in used_ours or j in used_theirs:
            continue
        used_ours.add(i)
        used_theirs.add(j)
        pairs.append(Pair(ours[i], theirs[j]))
    pairs += [Pair(o, None) for i, o in enumerate(ours) if i not in used_ours]
    pairs += [Pair(None, c) for j, c in enumerate(theirs) if j not in used_theirs]
    return pairs


def summarise(pairs: list[Pair]) -> dict:
    both = [p for p in pairs if p.ours and p.theirs]
    diffs = Counter(p.theirs.billsec - p.ours.billsec for p in both)
    plus_one = diffs.get(1, 0) / len(both) if both else 0.0
    basis_match = (sum(1 for p in both if p.theirs.billsec == p.ours.trunk_basis) / len(both)
                   if both else 0.0)
    only_ours = sum(1 for p in pairs if p.ours and not p.theirs)
    return {
        "matched": len(both),
        "match_rate": round(len(both) / (len(both) + only_ours), 4) if both or only_ours else 0.0,
        "only_ours": only_ours,
        "only_carrier": sum(1 for p in pairs if p.theirs and not p.ours),
        "diff_histogram": {str(d): n for d, n in sorted(diffs.items())},
        "share_plus_one": round(plus_one, 4),
        "share_basis_match": round(basis_match, 4),
        "minutes_ours": round(sum(p.ours.billsec for p in pairs if p.ours) / 60, 2),
        "minutes_trunk_basis": round(sum(p.ours.trunk_basis for p in pairs if p.ours) / 60, 2),
        "minutes_carrier": round(sum(p.theirs.billsec for p in pairs if p.theirs) / 60, 2),
    }


def verdict(summary: dict) -> bool:
    """PASS: most of our calls were found, and the carrier billed exactly the seconds
    we accrue trunk cost on (ceil of billmsec on FreeSWITCH; billsec + 1 before)."""
    return summary["match_rate"] >= PASS_MATCH_RATE and summary["share_basis_match"] >= PASS_SHARE


def load_our_calls(start: datetime, end: datetime, trunk_id: Optional[int]) -> list[OurCall]:
    from sqlalchemy import text
    from shared.database import get_sync_session_factory

    sql = ("SELECT id, callee, call_start, billsec, billmsec FROM call_records "
           "WHERE call_start >= :start AND call_start < :end AND billsec > 0")
    params = {"start": start, "end": end}
    if trunk_id is not None:
        sql += " AND outgoing_trunk_id = :trunk"
        params["trunk"] = trunk_id
    session = get_sync_session_factory()()
    try:
        rows = session.execute(text(sql), params).fetchall()
    finally:
        session.close()
    return [OurCall(id=r.id, callee=r.callee or "", start=r.call_start, billsec=int(r.billsec),
                    billmsec=None if r.billmsec is None else int(r.billmsec)) for r in rows]


def main(argv=None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--carrier", required=True, help="carrier CDR CSV (callee,start,billsec)")
    ap.add_argument("--from", dest="start", required=True, help='window start, "YYYY-MM-DD HH:MM:SS"')
    ap.add_argument("--to", dest="end", required=True, help="window end (exclusive)")
    ap.add_argument("--trunk", type=int, default=None, help="our outgoing_trunk_id (RG: 4)")
    ap.add_argument("--tolerance", type=int, default=5, help="max start-time gap in seconds")
    ap.add_argument("--offset", type=int, default=0, help="carrier clock minus ours, seconds")
    args = ap.parse_args(argv)

    start, end = datetime.strptime(args.start, _TS), datetime.strptime(args.end, _TS)
    shift = timedelta(seconds=args.offset)
    theirs = [c for c in load_carrier_csv(args.carrier) if start <= c.start - shift < end and c.billsec > 0]
    summary = summarise(match_calls(load_our_calls(start, end, args.trunk), theirs,
                                    tolerance_s=args.tolerance, offset_s=args.offset))
    summary["pass_rule"] = f"match_rate >= {PASS_MATCH_RATE} and share_basis_match >= {PASS_SHARE}"
    summary["pass"] = verdict(summary)
    print(json.dumps(summary, indent=2))
    return 0 if summary["pass"] else 1


if __name__ == "__main__":
    sys.exit(main())
