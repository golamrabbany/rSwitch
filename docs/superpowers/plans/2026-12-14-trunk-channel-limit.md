# Trunk Channel Limit Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Enforce `trunks.max_channels` on outgoing (and transit) calls: skip a full trunk for the next one with room, busy (486) when none has room.

**Architecture:** Same mechanism as the SIP/account limits in `python-services/call_control/channel_limit.py`: FreeSWITCH mod_hash counts (`limit hash rswitch_trunk <tid> -1`), the engine decides by a System Setting read through the 15 s cache. The slot lives on the caller's channel and FS frees it at hangup.

**Tech Stack:** Python 3 engine (pytest, asyncio fakes), Laravel 12 migration (PHPUnit via sail).

**Spec:** `docs/superpowers/specs/2026-12-14-trunk-channel-limit-design.md`

## Global Constraints
- Realm `rswitch_trunk`; setting key `trunk_channel_limit_mode`, values `off|log|enforce`, migration inserts `enforce`.
- Log tag `TRUNK_CHANNEL_LIMIT` ("would reject" in log mode, "reject" in enforce); reject reason `TRUNK_CHANNEL_LIMIT` → `hangup USER_BUSY`, never answered.
- `max_channels` NULL/<=0/unparseable = no limit. Any counting error = call allowed (fail open).
- Never refuse inbound carrier calls; never refuse at failover time (count only).

## Review Focus
- Primary full, failover has room → call goes out on the failover trunk, CDR `outgoing_trunk_id` = failover (test in Task 3).
- All trunks full → SIP and account slots released too, so a refused call does not hold the client's slots (Task 3).
- Same trunk on two routes (`01`, `8801` both trunk 4) → counted once, not twice (Task 2: candidates de-duplicated by tid).
- Failover dial after a primary failure → primary's trunk slot released, failover's taken (Task 3, flows).
- Log mode with a full trunk → call proceeds on the primary unchanged (Task 2).

---

### Task 1: Setting migration

**Files:**
- Create: `database/migrations/2026_12_14_000006_add_trunk_channel_limit_mode_setting.php` (copy of `..._000002_add_account_channel_limit_mode_setting.php`)
- Test: `tests/Feature/Admin/TrunkChannelLimitSettingTest.php`

- [ ] Step 1: test `test_migration_adds_trunk_channel_limit_mode_as_enforce`: row with key `trunk_channel_limit_mode`, value `enforce`, group `sip`, sort_order 52, label `Trunk channel limit`.
- [ ] Step 2: run `./vendor/bin/sail test --filter=TrunkChannelLimitSettingTest < /dev/null` → FAIL.
- [ ] Step 3: migration (idempotent insert, `Cache::forget('setting:trunk_channel_limit_mode')`, down deletes). Description: "How each trunk's Max Channels is applied to outgoing calls. A full trunk is skipped for the next trunk on the route; when none has room the call gets 486 Busy. Log only counts and logs. Takes effect within 15 seconds."
- [ ] Step 4: test PASS. Step 5: commit.

### Task 2: channel_limit trunk helpers

**Files:** Modify `python-services/call_control/channel_limit.py`; Test `python-services/tests/test_channel_limit.py`

**Interfaces (produces):**
- `TRUNK_REALM = "rswitch_trunk"`, `TRUNK_SETTING = "trunk_channel_limit_mode"`; `admit(..., kind="trunk")` logs with tag `TRUNK_CHANNEL_LIMIT`.
- `async def pick_trunk(conn, candidates: list, mode: str) -> object | None` — `candidates` are route rows (attrs `tid`, `trunk_max_channels`) in preference order. De-duplicate by `tid`; for each, `admit(conn, tid, f"trunk {tid}", max, mode, realm=TRUNK_REALM, kind="trunk")`; return the first admitted row (its slot kept), `None` if none. `mode == "off"` → return `candidates[0]` without counting.
- `async def has_room(conn, tid: int, max_channels) -> bool` — `api("limit_usage hash rswitch_trunk <tid>")`, True when no limit, unparseable reply, or usage < max.
- `async def move_slot(conn, from_tid: int, to_tid: int) -> None` — `release(conn, TRUNK_REALM, from_tid)` then `exec("limit", "hash rswitch_trunk <to_tid> -1")`; swallows errors.

- [ ] Step 1: tests (using existing `Conn`; extend it so `api("limit_usage ...")` returns a configurable number):
  - `test_pick_trunk_first_with_room` (usage 3, max 600 → primary row, calls == `[("limit","hash rswitch_trunk 4 -1")]`)
  - `test_pick_trunk_full_primary_falls_to_next_and_releases` (Conn answering usage 601 then 1 → second row; a `uuid_limit_release uuid-1 hash rswitch_trunk 4` api call present)
  - `test_pick_trunk_none_with_room_returns_none` (enforce)
  - `test_pick_trunk_log_mode_keeps_primary` (usage 700 max 600 → primary, caplog has `TRUNK_CHANNEL_LIMIT would reject`)
  - `test_pick_trunk_same_tid_counted_once` (two rows tid 4 → one `limit` call)
  - `test_pick_trunk_off_does_not_count`
  - `test_has_room` parametrized: (usage 599, max 600, True), (600, 600, False), ("-ERR", 600, True), (5, None, True)
  - `test_move_slot_releases_then_counts`
- [ ] Step 2: `cd python-services && python -m pytest tests/test_channel_limit.py -q` → new tests FAIL.
- [ ] Step 3: implement. Step 4: PASS. Step 5: commit.

### Task 3: Outbound + failover + busy

**Files:** Modify `python-services/call_control/outbound_handler.py` (after "Drop any unreachable failover candidates", ~line 880), `python-services/call_control/flows.py` (`run_outbound` reject branch + failover branch); Tests `python-services/tests/test_channel_limit.py`, `python-services/tests/test_flows.py`

**Interfaces:** consumes Task 2. Produces channel var `rswitch_trunk_slot=<tid>` (set via `agi.set_variable`) when a trunk slot was taken.

- [ ] Step 1: tests
  - `test_trunk_channel_limit_reject_is_busy_too` (copy of the account one with reason `TRUNK_CHANNEL_LIMIT`).
  - flows `test_failover_moves_the_trunk_slot`: route sets `rswitch_trunk_slot=4`, `ROUTE_FAILOVER=FAILOVER` (tid 7), bridges `["USER_BUSY","SUCCESS"]` → executed contains `("api","uuid_limit_release a-1 hash rswitch_trunk 4")` then `("limit","hash rswitch_trunk 7 -1")` before the second bridge.
  - flows `test_failover_without_trunk_slot_moves_nothing`.
- [ ] Step 2: run → FAIL.
- [ ] Step 3: outbound_handler: `mode = channel_limit.get_mode(session, key=channel_limit.TRUNK_SETTING)`; `chosen = await channel_limit.pick_trunk(agi, [primary] + remaining, mode)`. `None` → release SIP slot (`REALM`, row.id) and account slot (`ACCOUNT_REALM`, row.uid), `_reject(... "TRUNK_CHANNEL_LIMIT" ...)` with `trunk_id=primary.tid` if `_reject` takes it, return. Else `primary = chosen`, `remaining = [r for r in routes if r.tid != primary.tid and await has_room(...)]` (only when mode == "enforce"), and if mode != "off" set `rswitch_trunk_slot`. flows: reason tuple gains `"TRUNK_CHANNEL_LIMIT"`; before failover dial, if `rswitch_trunk_slot` var set and `trunk_id(failover)` differs, `move_slot`.
- [ ] Step 4: `python -m pytest tests -q` → all PASS (same pre-existing failures only). Step 5: commit.

### Task 4: Transit

**Files:** Modify `python-services/call_control/transit_handler.py` (after `routes` fetched); Test `python-services/tests/test_channel_limit.py`

- [ ] Step 1: test `test_transit_full_trunk_means_no_route`: fake session returning one route row (tid 4, max 1), Conn usage 2, mode enforce → `TransitCallHandler()._process(...)` returns False, no CDR insert.
- [ ] Step 2: FAIL. Step 3: `primary = await pick_trunk(agi, routes, mode)`; None → verbose + `return False`; failover = first other-tid row. Step 4: PASS. Step 5: commit.

### Task 5: Deploy (user OK for engine restart)
- [ ] Gate sha256 of the 5 files vs `f99842e`; back up; copy; `php artisan migrate --force`; `supervisorctl restart rswitch-api` at a quiet moment; verify `fs_cli -x "limit_usage hash rswitch_trunk 4"` tracks `show calls count`; grep engine log for `TRUNK_CHANNEL_LIMIT`; check in-flight CDRs around the restart.
