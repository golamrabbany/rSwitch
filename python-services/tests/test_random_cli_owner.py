"""Random CLI: the pool number's owner is billed, so the owner must be able to pay.

The check used to look the owner's rate up with the raw dialled number (017...),
while rates are stored as 88017...: no rate was found, the check was skipped, and
any owner was chosen, even one without balance. When a rate was found it only
required one second at the rate, not the first billable block. `cli_owner_can_pay`
applies the same admission rules the call itself will face.
"""

from decimal import Decimal as D
from types import SimpleNamespace

from call_control.outbound_handler import cli_owner_can_pay


def owner(balance="1.00", credit="0", billing="prepaid", min_balance="0"):
    return SimpleNamespace(balance=D(balance), credit_limit=D(credit), billing_type=billing,
                           min_balance_for_calls=D(min_balance))


def rate(per_min="0.60", mn=0, inc=1, fee="0"):
    return SimpleNamespace(rate_per_minute=D(per_min), min_duration=mn,
                           billing_increment=inc, connection_fee=D(fee))


def test_prepaid_owner_who_can_pay_the_first_block():
    assert cli_owner_can_pay(owner("1.00"), rate())


def test_prepaid_owner_with_zero_balance_is_skipped():
    assert not cli_owner_can_pay(owner("0"), rate())


def test_one_second_is_not_enough_under_a_60_60_rate():
    # 0.50 covers 50 s at 0.60/min, but the first billable block is 60 s (0.60).
    assert not cli_owner_can_pay(owner("0.50"), rate(mn=60, inc=60))


def test_owner_without_a_rate_is_skipped():
    # The call would be refused CLIENT_NO_RATE: try another pool number instead.
    assert not cli_owner_can_pay(owner("100"), None)
    assert not cli_owner_can_pay(owner("100", billing="postpaid"), None)


def test_below_min_balance_is_skipped():
    assert not cli_owner_can_pay(owner("5", min_balance="10"), rate())


def test_postpaid_owner_with_a_rate_can_pay():
    assert cli_owner_can_pay(owner("0", billing="postpaid"), rate())


def test_free_rate_needs_no_balance():
    assert cli_owner_can_pay(owner("0"), rate(per_min="0"))
