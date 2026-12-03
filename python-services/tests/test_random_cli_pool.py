"""Random CLI: picking up to 50 random pool numbers must not block the engine.

It used to be one `ORDER BY RAND()` query joining every user of the reseller on every
call: on RG (2000-account pool, Dec 2026) a full scan + filesort of ~30-70 ms that
ran inside the event loop and held up everything else, live listening included.
Now the pool's ids are cached per reseller for a minute; each call samples from
them and reads only the sampled rows by primary key, with status checked fresh.
"""

import pytest
from sqlalchemy import create_engine, text
from sqlalchemy.orm import Session

from call_control import outbound_handler as oh


@pytest.fixture
def db():
    engine = create_engine("sqlite://")
    with engine.begin() as c:
        c.execute(text("""CREATE TABLE users (id INTEGER PRIMARY KEY, parent_id INTEGER, status TEXT,
            balance NUMERIC, credit_limit NUMERIC, billing_type TEXT, rate_group_id INTEGER,
            min_balance_for_calls NUMERIC, destination_whitelist_enabled INTEGER,
            daily_call_limit INTEGER, daily_spend_limit NUMERIC)"""))
        c.execute(text("""CREATE TABLE sip_accounts (id INTEGER PRIMARY KEY, user_id INTEGER,
            status TEXT, caller_id_number TEXT)"""))
        c.execute(text("INSERT INTO users (id, parent_id, status, balance) VALUES (47, NULL, 'active', 10)"))
        c.execute(text("INSERT INTO sip_accounts VALUES (470, 47, 'active', '09600000470')"))   # the reseller's own
        for i in range(1, 121):                                       # 120 clients of reseller 47
            c.execute(text("INSERT INTO users (id, parent_id, status, balance) VALUES (:u, 47, 'active', 1)"),
                      {"u": 1000 + i})
            c.execute(text("INSERT INTO sip_accounts VALUES (:s, :u, 'active', :n)"),
                      {"s": 5000 + i, "u": 1000 + i, "n": f"0960{i:07d}"})
        c.execute(text("INSERT INTO users (id, parent_id, status, balance) VALUES (2000, 99, 'active', 1)"))
        c.execute(text("INSERT INTO sip_accounts VALUES (9000, 2000, 'active', '09699999999')"))  # other reseller
        c.execute(text("INSERT INTO sip_accounts VALUES (9001, 1001, 'active', '')"))            # no CLI
        c.execute(text("INSERT INTO users (id, parent_id, status, balance) VALUES (3000, 47, 'suspended', 1)"))
        c.execute(text("INSERT INTO sip_accounts VALUES (9002, 3000, 'active', '09600009002')"))  # suspended owner
    oh._cli_pool_cache.clear()
    with Session(engine) as s:
        yield s
    oh._cli_pool_cache.clear()


def test_candidates_are_active_numbers_of_the_resellers_pool(db):
    got = oh.random_cli_candidates(db, reseller_id=47, self_sip_id=5001)
    ids = {c.sip_id for c in got}
    assert len(got) == 50
    assert ids <= ({470} | set(range(5002, 5121)))       # never self, other resellers, blank CLI or suspended
    assert all(c.caller_id_number for c in got)
    assert {"uid", "parent_id", "balance", "rate_group_id", "daily_spend_limit"} <= set(got[0]._fields)


def test_the_choice_is_random(db):
    orders = {tuple(c.sip_id for c in oh.random_cli_candidates(db, 47, 5001)) for _ in range(5)}
    assert len(orders) > 1


def test_small_pool_returns_everyone_eligible(db):
    db.execute(text("UPDATE sip_accounts SET status = 'inactive' WHERE id > 5003 AND id < 9000"))
    got = oh.random_cli_candidates(db, 47, 5001)
    assert {c.sip_id for c in got} == {470, 5002, 5003}


def test_a_number_switched_off_after_caching_is_not_used(db):
    oh.random_cli_candidates(db, 47, 5001)                    # pool cached
    db.execute(text("UPDATE sip_accounts SET status = 'inactive' WHERE id != 5002 AND id < 9000"))
    db.execute(text("UPDATE users SET status = 'suspended' WHERE id = 1002"))
    assert oh.random_cli_candidates(db, 47, 5001) == []


def test_the_pool_is_read_once_a_minute_not_per_call(db, monkeypatch):
    now = [1000.0]
    monkeypatch.setattr(oh.time, "monotonic", lambda: now[0])
    oh.random_cli_candidates(db, 47, 5001)
    db.execute(text("INSERT INTO users (id, parent_id, status, balance) VALUES (4000, 47, 'active', 1)"))
    db.execute(text("INSERT INTO sip_accounts VALUES (9100, 4000, 'active', '09600009100')"))
    db.execute(text("UPDATE sip_accounts SET status = 'inactive' WHERE id != 9100 AND id < 9000"))
    assert oh.random_cli_candidates(db, 47, 5001) == []      # cached pool does not know 9100 yet
    now[0] += 61
    assert [c.sip_id for c in oh.random_cli_candidates(db, 47, 5001)] == [9100]
