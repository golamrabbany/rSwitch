# FreeSWITCH end-to-end results

Run: `./vendor/bin/sail up -d && docker/sipp/run-e2e.sh` (2026-11-08, FreeSWITCH 1.10.12 in Docker).
Two consecutive runs, 27/27 checks each (ten scenarios), exit 0. Teardown verified: no test rows, gateway files or containers left.

Real SIP and RTP throughout: SIPp phones and carriers, FreeSWITCH, the rSwitch engine over ESL, Laravel
provisioning, MySQL CDRs, billing. Assertions read `call_records` and FreeSWITCH state, never SIPp's exit code.

## Output (second run)

```
PASS  1: answered
PASS  1: billsec 4..6 [billsec=5]
PASS  1: duration >= billsec + 2 (ring) [duration=7]
PASS  1: call_flow
PASS  1: customer leg RTP captured [rx=250]
PASS  1: trunk leg RTP captured [rx=252]
PASS  1: rated (total_cost > 0)
PASS  2: busy
PASS  2: cause 17
PASS  3: no answer
PASS  3: cause 19 (as Asterisk stored a bare 480)
PASS  4: cancel
PASS  4: cause 127 (as RG history)
PASS  5: answered on failover
PASS  5: CDR trunk = primary (existing behaviour)
PASS  5: trunk RTP from the answering leg [rx=153]
PASS  6: phone registered
PASS  6: answered
PASS  6: call_flow
PASS  7: 403 from FreeSWITCH
PASS  7: no CDR
PASS  8: rejected
PASS  8: reason NO_BALANCE
PASS  9: recording > 40 KB [size=63724]
PASS  10: CDR finalised after engine restart
PASS  10: answered
PASS  10: full talk time billed [billsec=30]
passed=27 failed=0
```

## What the runs found (all fixed, each with a failing test first)

| Run | Symptom | Root cause | Fix |
|---|---|---|---|
| 1 | `Invalid Gateway` on every outbound call | Laravel `EslClient` decoded headers with `urldecode`, turning `+OK` into ` OK`; every provisioning call reported "authentication rejected" | `rawurldecode` |
| 1 | CDRs stuck `in_progress` | `execute()` on an already-hung-up channel waited forever for EXECUTE_COMPLETE | return at once after hangup / `-ERR`; 2 s grace for interrupted apps |
| 1 | Failover / forwarding impossible | FreeSWITCH hangs the caller up after a failed bridge unless `continue_on_fail` is set (Asterisk's `Dial()` fell through) | set `continue_on_fail=true` before the first dial |
| 2 | Inbound DID calls `FAILED` | directory domain had no `dial-string`, so `user/...` bridges failed | serve the dial-string |
| 2-3 | Trunk RTP stats only for the first call | `main.py` background tasks were bare `asyncio.create_task()`; the leg listener was garbage-collected | `shared.background.spawn()` keeps references and logs deaths |
| review | Engine restart mid-call: call survives, CDR stays `in_progress`, unbilled | CDR id lived only in engine memory | `CDR_UUID` on the caller's channel; leg listener finalises lost CDRs (scenario 10) |
| review | Bare carrier 480/503 stored as 18/41 (Asterisk: 19/34) | FreeSWITCH's own SIP→cause table | Asterisk's table for bare SIP codes; carrier Q.850 Reason still wins (measured) |

## Existing behaviour the tests pin (same as Asterisk, not changed)

- A failed-over call's CDR keeps the **primary** trunk in `outgoing_trunk_id`, so `trunk_cost` uses the primary's rates.
- `_weighted_select` pools every route sharing the best priority across prefix lengths, so a shorter-prefix route
  with the same priority competes at random with the longest match.
- A prepaid client at exactly 0 balance is admitted with a 60 s minimum cap; only below `min_balance_for_calls` is
  a call refused (`NO_BALANCE`).
- "No answer" is exercised with a carrier 480 (what RG's carrier sends); the outbound ring timeout is hardcoded 90 s.

## Known gap (open, Plan 2)

A caller hangup that happens *while the engine is down* is still missed, so that CDR stays unbilled. Scenario 10's
call is 30 s long so it outlasts a slow Docker restart. RG's measured restart is 1-2 s, but at ~1.2 calls/s
that is still a few calls per restart. Planned fix: FreeSWITCH keeps each call's hangup details
(`api_reporting_hook` into `mod_hash`) until the engine reconnects and sweeps them.
