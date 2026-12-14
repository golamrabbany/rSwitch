# Trunk channel limit — design (2026-12-14)

## Intent
Make `trunks.max_channels` a real cap on concurrent outgoing calls per trunk. Today the
engine selects it (`trunk_max_channels`) but never checks it, so it is only a label.
The user asked for it to be enforced.

## Facts (RG, 14 Dec)
- One trunk, MMCL-001 (#4, `both`, max 600), routes `01` and `8801`; no inbound traffic on it.
- Peak concurrent calls on it 145-148/day for the last 6 days: 600 refuses nothing today.

## Approaches
1. **Count in FreeSWITCH (mod_hash), engine decides — chosen.** Same as the SIP and
   account limits (`call_control/channel_limit.py`): `limit hash rswitch_trunk <tid> -1`
   on the caller's channel, `limit_usage` is the call's position, FS frees the slot at
   hangup, survives an engine restart.
2. Count in Redis from the engine — rejected: leaks on crash/restart, needs its own cleanup.
3. Carrier-side / sofia gateway setting — rejected: sofia gateways have no max-calls.

## Design
- Setting `trunk_channel_limit_mode` (off | log | enforce), group `sip`, set to
  **enforce** by its migration (user asked to enforce; 600 is 4x the peak).
  Read through the existing 15 s cache in `channel_limit.get_mode`.
- Outbound (`outbound_handler`): after the reachability step, try the primary trunk's
  slot; if full (enforce), release it and try each `remaining` route's trunk in order,
  promoting the first with room (as for unreachable trunks). None with room: release
  the SIP and account slots and `_reject(... "TRUNK_CHANNEL_LIMIT")` → flows answers
  486 USER_BUSY (like CHANNEL_LIMIT), not answered, not billed. Log mode: log
  `TRUNK_CHANNEL_LIMIT would reject`, let the call through on the primary.
- Failover candidate: only routes whose trunk is not full are offered as failover.
- Failover dial (`flows.run_outbound`): before dialling the failover trunk, release the
  primary's trunk slot and count the call on the failover trunk (count only, never refuse
  at that point — the call already passed admission).
- Transit (`transit_handler` / `run_transit`): same admit on its primary trunk; over the
  limit in enforce → no transit route (existing "no route" path).
- Trunk max_channels <= 0 or NULL = no limit. Any error in counting → call allowed.

## Non-goals
- No counting of inbound calls (none on the trunk) and never refusing carrier-sent calls.
- No UI beyond the System Settings row the migration creates.

## Deploy
Engine restart of `rswitch-api` (user OK, quiet moment) + `php artisan migrate`.
Check in-flight CDRs after, as on 6 Dec.
