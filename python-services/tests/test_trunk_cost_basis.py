"""Trunk (carrier) cost basis: talk time (billsec), plus the carrier's round-up.

Two separate findings are encoded here, in the order they were discovered.

1. **Basis is billsec, not duration.** Commit e410975 computed ``trunk_cost``
   from ``cdr.duration`` (the full ring+talk window) on the assumption that the
   carrier bills ring time. The MMCL-001 carrier CDR for 2026-06-20 disproves
   this: every carrier ``BILLABLE_DURATION`` equals our ``billsec`` (within 1s of
   per-second rounding) and runs ~14s/call BELOW ``duration``. Fixed in bc6a5bb.

2. **The carrier rounds UP; Asterisk truncates DOWN.** Commit e4583ed added a
   +1s correction for answered calls. Reconciliation against the MMCL carrier CDR
   for 2026-07-01..07 (45,954 calls matched on A-party CLI + B-party MNP number)
   found the carrier billed exactly ``billsec + 1`` on 89.00% of calls and exactly
   ``billsec`` on 9.90%. Without the correction we under-accrued 0.605% across the
   week; with it we over-accrue 0.168% — a 3.6x accuracy improvement that errs on
   the safe side for a payable.

These tests originally asserted the pre-e4583ed behaviour and were never updated
when the +1 landed, so they sat red while asserting the opposite of the deployed,
evidence-backed intent. That is worse than no test: the obvious way to make them
pass is to delete the +1 and silently reintroduce a 0.6% under-accrual on every
carrier invoice.

The +1 is safe only because both rate groups use ``billing_increment = 1``
(verified 2026-07-21). Under a 30/6 or 60/60 policy it could tip a call into a
whole extra increment — revisit these tests if the increment policy changes.
"""

from billing.cost_basis import trunk_billable_seconds


def test_trunk_cost_billed_on_billsec_not_duration():
    # Real call from the carrier reconciliation: billsec=43, duration=50.
    # Basis is billsec (43), not duration (50); +1 is the carrier's round-up.
    assert trunk_billable_seconds(billsec=43, duration=50) == 44


def test_trunk_basis_excludes_ring_time():
    # As ring/PDD grows, duration grows but the carrier-billed seconds must not.
    # 160s duration must not leak into the basis: 100 talk + 1 round-up.
    assert trunk_billable_seconds(billsec=100, duration=160) == 101


def test_trunk_basis_matches_when_no_ring():
    # No ring time → billsec == duration → basis is unambiguous.
    assert trunk_billable_seconds(billsec=72, duration=72) == 73


def test_ring_time_never_enters_the_basis():
    """The whole point of finding 1: duration must not influence the result."""
    assert trunk_billable_seconds(billsec=30, duration=30) \
        == trunk_billable_seconds(billsec=30, duration=300)


def test_unanswered_calls_never_accrue_trunk_cost():
    """0 must stay 0 -- the +1 applies only to answered calls.

    If the round-up were applied unconditionally, every one of the ~74% of calls
    that never answer would accrue a second of carrier cost.
    """
    assert trunk_billable_seconds(billsec=0, duration=0) == 0
    assert trunk_billable_seconds(billsec=0, duration=45) == 0


# --- 3. FreeSWITCH reports talk time in milliseconds ---------------------------
# The +1 existed only because Asterisk's billsec was already truncated and the
# fraction lost. FreeSWITCH gives billmsec: round it UP exactly as the carrier
# does, instead of the +1 that over-accrued 0.168% (whole-second calls).

from types import SimpleNamespace

from billing.cost_basis import trunk_billable_seconds_for


def test_fractional_talk_rounds_up_like_the_carrier():
    assert trunk_billable_seconds(billsec=61, duration=70, billmsec=61001) == 62
    assert trunk_billable_seconds(billsec=61, duration=70, billmsec=61999) == 62


def test_whole_second_talk_is_not_padded():
    # The case the +1 over-charged: exactly 61.000 s is 61, not 62.
    assert trunk_billable_seconds(billsec=61, duration=70, billmsec=61000) == 61


def test_glare_answer_bills_one_second():
    # Answered with sub-second (or zero-reported) talk: the carrier bills 1 s.
    assert trunk_billable_seconds(billsec=1, duration=9, billmsec=400) == 1
    assert trunk_billable_seconds(billsec=1, duration=9, billmsec=0) == 1


def test_unanswered_stays_zero_with_billmsec():
    assert trunk_billable_seconds(billsec=0, duration=30, billmsec=0) == 0


def test_without_billmsec_the_asterisk_rule_still_applies():
    # Asterisk-era CDRs (billmsec NULL) keep the measured +1.
    assert trunk_billable_seconds(billsec=61, duration=70, billmsec=None) == 62


def test_cdr_helper_uses_the_cdr_billmsec():
    cdr = SimpleNamespace(billsec=61, duration=70, billmsec=61000)
    assert trunk_billable_seconds_for(cdr) == 61
    legacy = SimpleNamespace(billsec=61, duration=70)          # no attribute at all
    assert trunk_billable_seconds_for(legacy) == 62


def test_rating_prices_trunk_cost_through_the_cdr_helper():
    # Both trunk-cost call sites must go through the helper, or billmsec is ignored.
    import inspect
    from billing import rating
    src = inspect.getsource(rating)
    assert "trunk_billable_seconds(cdr.billsec, cdr.duration)" not in src
    assert src.count("trunk_billable_seconds_for(cdr)") == 2
