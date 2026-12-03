"""How long a prepaid caller may talk: never longer than the balance pays for.

The outbound handler used to cap a prepaid call at max(60, balance / rate), so a
balance of 0 (or of less than a minute's worth) still got a free 60 seconds.
`affordable_seconds` is the talk time whose charge, under the rate's X/Y
increment policy and connection fee, the available balance fully covers; 0 means
the call must be refused.
"""

from decimal import Decimal as D

import pytest

from billing.cost_basis import affordable_seconds, billable_seconds


def afford(available, rate, min_duration=0, increment=1, fee="0"):
    return affordable_seconds(D(available), D(rate), min_duration, increment, D(fee))


def test_zero_balance_affords_nothing():
    assert afford("0", "0.60") == 0


def test_negative_balance_affords_nothing():
    assert afford("-5", "0.60") == 0


def test_per_second_billing_affords_balance_over_rate():
    # 0.60/min = 0.01/s; 1.00 pays exactly 100 s.
    assert afford("1.00", "0.60") == 100


def test_less_than_one_block_affords_nothing():
    # 60/60: the first minute costs 0.60; 0.50 cannot pay it.
    assert afford("0.50", "0.60", min_duration=60, increment=60) == 0


def test_rounds_down_to_whole_increments():
    # 60/60: 1.00 buys 100 s of rate but only one whole 60 s block.
    assert afford("1.00", "0.60", min_duration=60, increment=60) == 60
    # 30/6: 0.40 buys 40 s of rate -> 36 s (six 6 s blocks).
    assert afford("0.40", "0.60", min_duration=30, increment=6) == 36


def test_connection_fee_is_paid_first():
    assert afford("0.10", "0.60", fee="0.10") == 0
    assert afford("0.20", "0.60", fee="0.10") == 10


def test_capped_at_four_hours():
    assert afford("1000000", "0.60") == 14400


def test_decimal_balance_is_exact():
    # 0.18/min = 0.003/s; 0.30 pays exactly 100 s (float division gives 99).
    assert afford("0.30", "0.18") == 100


@pytest.mark.parametrize("available,rate,mn,inc,fee", [
    ("1.00", "0.60", 0, 1, "0"), ("1.00", "0.60", 60, 60, "0"), ("0.40", "0.60", 30, 6, "0"),
    ("0.73", "0.45", 30, 6, "0.05"), ("12.34", "1.20", 1, 1, "0"), ("0.07", "0.42", 0, 6, "0"),
])
def test_the_charge_for_the_cap_never_exceeds_the_balance(available, rate, mn, inc, fee):
    secs = afford(available, rate, mn, inc, fee)
    if secs:
        charge = D(billable_seconds(secs, mn, inc)) / 60 * D(rate) + D(fee)
        assert charge <= D(available)
        # ...and one more increment would not be affordable (unless at the 4 h cap).
        more = D(billable_seconds(secs + inc, mn, inc)) / 60 * D(rate) + D(fee)
        assert more > D(available)


def test_four_hour_cap_is_a_whole_number_of_increments():
    # 14400 is not a multiple of 7: the cap must not bill a block the balance
    # may not cover.
    assert afford("1000000", "0.60", increment=7) == (14400 // 7) * 7
