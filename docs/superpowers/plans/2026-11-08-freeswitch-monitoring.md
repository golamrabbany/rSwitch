# FreeSWITCH Monitoring and Cutover Blockers Implementation Plan (Plan 2 of 3)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Remove every remaining runtime dependency on Asterisk's AMI. Active Calls, phone registration status, trunk status, live listening, mid-call credit hang-ups and trunk health all come from FreeSWITCH. Close the last billing gap: calls that hang up while the engine is down.

**Architecture:** One long-lived inbound ESL connection in the engine (`monitoring/fs_monitor.py`) replaces `monitoring/ami_listener.py`. It exposes the **same public methods and the same WebSocket/HTTP payloads**, so `main.py`, the call handlers, the Laravel pages and the browser JavaScript do not change their contracts. Code that kills calls (Celery tasks) uses a small synchronous ESL client (`uuid_kill`). Live listening uses `mod_audio_stream`: one stereo L16 stream per call (caller left, callee right) into a new engine WebSocket, feeding the existing `ListenSessionManager`. The restart gap is closed by having FreeSWITCH itself remember each call's hangup details (`api_reporting_hook` → `mod_hash`) until the engine sweeps them.

**Tech Stack:** FreeSWITCH 1.10.12 (existing image) plus `mod_audio_stream` v1.1.0 (libwsc/libevent), Python asyncio (existing engine), Laravel 12, Docker SIPp e2e rig from Plan 1.

**Spec:** `~/.claude/projects/-Users-mgrnahid-projects-SarkarCom-rSwitch/memory/project_freeswitch_migration.md`, Plan 1 (`docs/superpowers/plans/2026-11-08-freeswitch-core-call-path.md`), and Plan 1's final-review findings in `docs/freeswitch/e2e-results.md` ("Known gap"). The behaviour to preserve is `python-services/monitoring/ami_listener.py` as it is on `master` @ `355e333`.

## Roadmap

| Plan | Scope | Status |
|---|---|---|
| 1 — Core call path | FreeSWITCH, ESL call flows, directory, trunks, CDRs, RTP quality | Merged to local `master` (`355e333`) |
| **2 — Monitoring + cutover blockers (this plan)** | Active Calls, registrations, trunk status, trunk health, live listening, credit hang-ups, restart-gap billing | — |
| 3 — Broadcast, installer, cutover | Voice broadcast via `originate`; installer; delete Asterisk code and config; RG runbook | not written |

`ami_listener.py`, `agi_server.py` and `agi_protocol.py` stay in the tree until Plan 3 deletes Asterisk. This plan stops *starting* them.

## Global Constraints

- **Payload contract is frozen.** WebSocket `/ws/live-calls` message `type`s stay `snapshot`, `call_start`, `call_answered`, `call_end`, `sip_registered`, `sip_unregistered`, with the same keys `ami_listener.py` sends today. `ActiveCall.to_dict()` keys stay identical. `GET /api/active-calls` keeps returning `{"calls", "stats", "ami_connected"}`; the key name `ami_connected` stays, and now means "monitor connected to FreeSWITCH". `GET /api/contacts` and `POST /api/contacts/status` keep their shapes.
- **One row per call** in Active Calls. FreeSWITCH legs are grouped under the caller leg's UUID, which becomes `linked_id` (B legs carry it as `Other-Leg-Unique-ID` on `CHANNEL_CREATE`).
- **`sip_accounts.last_registered_at` / `last_registered_ip` are written only on a registration *transition*** (new, or IP changed), as with Asterisk's `ContactStatus`. FreeSWITCH fires `sofia::register` on every re-REGISTER: about 4,002 phones every 60–300 s on RG.
- **Trunk availability semantics are unchanged:** a trunk is unavailable only when FreeSWITCH reports its gateway `DOWN`. Gateways have `ping=0` (Plan 1), so in practice that is never, which matches Asterisk's `qualify_frequency=0`.
- Engine settings come from `shared/config.py` (`fs_esl_host`, `fs_esl_port`, `fs_esl_password` exist since Plan 1). New: `listen_stream_secret: str = ""`; an empty value refuses all audio streams.
- `python-worker` and `python-beat` get `FS_ESL_HOST/PORT/PASSWORD` in `compose.yaml` (Celery kills calls).
- Background asyncio tasks use `shared.background.spawn()`, never a bare `asyncio.create_task` (Plan 1 lesson; a test enforces it).
- Tests: Python `cd python-services && venv/bin/pytest -q -p no:warnings`; PHP `docker compose exec -T laravel.test php artisan test`, with the same 10 pre-existing Auth/route failures as baseline. E2E `docker/sipp/run-e2e.sh` asserts on DB/FreeSWITCH state, never SIPp exit codes. Every task that touches calls adds its scenario there.
- Never push. One commit per task step that says so.

## Review Focus

1. **Registration storm**: a phone re-registering every 60 s with the same IP must cause no DB write and no `sip_registered` broadcast after the first; an IP change must cause both. Pinned in Task 2.
2. **Monitor reconnect**: after the ESL connection drops and comes back, calls that ended while it was down must disappear (snapshot reconcile), and live calls must reappear once, not twice. Pinned in Task 1.
3. **Kill metadata from before this deploy**: `rswitch:active_call:*` entries written before Task 4 have `channel` but no `uuid`. The kill paths must skip them with a log line, not crash or kill the wrong call. Pinned in Task 4.
4. **Listening must never affect the call**: stopping a listen session, the browser vanishing, or the audio WebSocket failing must not hang up or alter the call. When the call ends, the browser gets `call_ended` and exactly one audit row is written. Pinned in Task 6.
5. **Restart-gap double finalisation**: a CDR finalised by the flow must not be finalised again by the sweep or the listener (no double billing). `call_end IS NULL` is the single gate. Pinned in Task 5.

---

### Task 1: FreeSWITCH call monitor (Active Calls)

**Files:**
- Create: `python-services/monitoring/active_calls.py` (move `ActiveCall` here unchanged; `ami_listener.py` imports it from here)
- Create: `python-services/monitoring/fs_monitor.py`
- Create: `python-services/tests/fixtures/fs_events/` (captured events, see Step 1)
- Modify: `python-services/main.py` (start `get_monitor().connect()` instead of the AMI listener; every `get_ami_listener()` call becomes `get_monitor()`; health key `services["freeswitch_esl"]`)
- Modify: `python-services/call_control/outbound_handler.py:109,656-708` (`get_ami_listener` → `get_monitor`)
- Modify: `python-services/monitoring/metrics.py:136` (gauge reads `get_monitor().is_connected`)
- Test: `python-services/tests/test_fs_monitor_calls.py`

**Interfaces:**
- Produces in `fs_monitor.py`: `class FsMonitor` with exactly the public surface of `AMIListener` that is used today: `async connect()`, `async disconnect()`, `is_connected: bool` (property), `register_client(ws)`, `unregister_client(ws)`, `get_active_calls_list() -> list[dict]`, `get_stats() -> dict`, `active_count() -> int`, `get_call_legs(linked_id: str) -> tuple[Optional[ActiveCall], Optional[ActiveCall]]`, `async mark_call_rejected(unique_id: str, reason: str = "rejected")`, `get_registered_contacts() -> dict` (Task 2), `is_trunk_available(endpoint: str) -> bool` and `get_trunk_status_map() -> dict[str, str]` (Task 3). Plus `async handle_event(event: dict) -> None` (one ESL event, used by tests) and `async load_snapshot(channels_json: str) -> None`. Module function `get_monitor() -> FsMonitor` (singleton).
- Subscription: `event plain CHANNEL_CREATE CHANNEL_ANSWER CHANNEL_BRIDGE CHANNEL_HANGUP_COMPLETE CUSTOM sofia::register sofia::unregister sofia::expire sofia::gateway_state`. Reconnect every 5 s via `spawn()`. On every (re)connect: `api show channels as json` → `load_snapshot`, which **replaces** the call table (the reconcile for Review Focus 2) and broadcasts `snapshot`.
- Event → state mapping (the rules `ami_listener` implemented with Asterisk channel names):

| FreeSWITCH event | ActiveCall effect |
|---|---|
| `CHANNEL_CREATE`, `Caller-Direction: inbound` (caller leg) | new row: `unique_id = linked_id = Unique-ID`; `caller = Caller-Caller-ID-Number`, `callee = Caller-Destination-Number`; profile `internal` → `call_flow="outbound"`, `sip_account = variable_sip_auth_username` (or the `sip_acl_token` user), `client` via the existing SIP→client lookup; profile `external` → `call_flow="inbound"`, `trunk` from `fs_identity.trunk_endpoint_for_ip(variable_sip_network_ip)`; broadcast `call_start` |
| `CHANNEL_CREATE`, `Caller-Direction: outbound` (dialled leg) | tracked as a leg with `linked_id = Other-Leg-Unique-ID`; trunk from `variable_sip_gateway_name`; **no** `call_start`, so the row stays the caller leg's |
| `CHANNEL_ANSWER` / `CHANNEL_BRIDGE` on any leg | the displayed row (keyed by `linked_id`) gets `state="answered"`, `answered_at`; broadcast `call_answered` once |
| `CHANNEL_HANGUP_COMPLETE` | remove the leg; when the caller leg goes, broadcast `call_end` with `duration` and remove the row |
| `mark_call_rejected(uuid)` | as today: drop the row, broadcast `call_end` with `reason` |

The random-CLI display (`_enrich_cli` reading Redis `cli_map` by Asterisk uniqueid) keys on the FreeSWITCH `Unique-ID`. `outbound_handler.py:304` already publishes under `CHANNEL(uniqueid)`, which Plan 1 maps to `Unique-ID`.

- [ ] **Step 1: Capture fixtures.** With Plan 1's e2e fixture up (`php docker/sipp/e2e_fixture.php up …`), subscribe an ESL dumper (as in Plan 1 Task 4) to the event list above and place: an answered outbound call, a busy outbound call, an inbound DID call, a phone REGISTER, re-REGISTER (same IP), and unREGISTER (`Expires: 0`). Save each event as `tests/fixtures/fs_events/<name>.txt` (raw `text/event-plain` body), plus one `api show channels as json` reply taken mid-call as `channels_midcall.json`.
- [ ] **Step 2: Write the failing tests** in `test_fs_monitor_calls.py`, replaying fixtures through `handle_event` with a fake WebSocket client that records messages:
  - `test_outbound_call_is_one_row_with_phone_and_trunk`: after A create, B create, answer, there is one row; `call_flow == "outbound"`, `sip_account == "7770001"`, `trunk` starts with `trunk-both-`, `state == "answered"`.
  - `test_broadcast_sequence_matches_ami_listener`: message types in order are `call_start`, `call_answered`, `call_end`, and every message's keys equal the AMI listener's for the same type (assert against a literal key set copied from `ami_listener.py`).
  - `test_dialled_trunk_leg_never_shows_as_inbound`: the B-leg create alone produces no `call_start`.
  - `test_inbound_call_names_the_trunk`: inbound DID fixture gives `call_flow == "inbound"`, `trunk == "trunk-both-<id>"`.
  - `test_busy_call_ends_without_answer`: `call_end`, no `call_answered`.
  - `test_mark_call_rejected_removes_row`.
  - `test_snapshot_replaces_stale_calls`: rows A and B exist, `load_snapshot` with only B, then only B remains and `snapshot` is broadcast once. This is the reconnect reconcile.
  - `test_snapshot_twice_does_not_duplicate`.
  - `test_get_call_legs_returns_caller_then_callee`.
- [ ] **Step 3: Run them to verify they fail.** `venv/bin/pytest tests/test_fs_monitor_calls.py -q` → FAIL (module missing).
- [ ] **Step 4: Implement** `active_calls.py` (the move), `fs_monitor.py`, and the `main.py`/handler/metrics swaps. `ami_listener.py` keeps working by importing `ActiveCall` from the new module.
- [ ] **Step 5: Run the whole Python suite.** Expected: all pass, including the existing `test_call_direction`/`test_get_call_legs`, which still exercise `ami_listener` until Plan 3.
- [ ] **Step 6: E2E.** In `run-e2e.sh` scenario 1, while the call is up (after answer, before BYE), `curl -s python-api:8000/api/active-calls` from the laravel container. Assert exactly one call with `caller == 7770001`, `state == answered`, and `ami_connected == true`; after the call, zero calls. Run the suite: all scenarios pass.
- [ ] **Step 7: Commit** `feat(monitoring): Active Calls from FreeSWITCH events`.

---

### Task 2: Registrations and `last_registered_at`

**Files:**
- Modify: `python-services/monitoring/fs_monitor.py`
- Modify: `app/Http/Controllers/{Admin,Reseller,Client}/SipAccountController.php` (shell fallback → ESL)
- Create: `app/Services/FreeSwitch/Registrations.php`
- Test: `python-services/tests/test_fs_monitor_registrations.py`, `tests/Feature/FreeSwitch/RegistrationsTest.php`

**Interfaces:**
- `FsMonitor.get_registered_contacts() -> dict[str, dict]`: `username → {"ip", "port", "user_agent", "registered_at", "status": "Avail"}`, the same shape as today. Bootstrapped on connect from `api show registrations as json` (rows: `reg_user`, `network_ip`, `network_port`, `user_agent`).
- `sofia::register` → if the user is new, or `network_ip` differs from the stored IP: update the map, broadcast `sip_registered` (same keys as today), and `UPDATE sip_accounts SET last_registered_at = NOW(), last_registered_ip = :ip WHERE username = :u`. Otherwise refresh `registered_at` in memory only. `sofia::unregister` / `sofia::expire` → remove, broadcast `sip_unregistered`.
- PHP: `Registrations::forUsernames(array $usernames): array` returns `username => ['ip' => ..., 'status' => 'Avail']` from `EslClient::api('show registrations as json')`. It replaces each controller's `shell_exec('sudo /usr/local/sbin/rswitch-asterisk-status contacts')` fallback, which is still used only when the engine's `/api/contacts/status` call fails.

- [ ] **Step 1: Write the failing Python tests:** `test_first_register_writes_db_and_broadcasts`; `test_reregister_same_ip_is_silent` (Review Focus 1: a second identical event produces zero DB writes and zero broadcasts); `test_ip_change_writes_and_broadcasts`; `test_unregister_and_expire_remove`; `test_bootstrap_from_show_registrations`. Use a stub session that records UPDATEs, and Task 1's fixtures.
- [ ] **Step 2: Write the failing PHP test** `RegistrationsTest` with a `FakeEslClient` returning a captured `show registrations as json` body: asks for two usernames, gets the one registered with its IP; ESL down gives `[]` with no exception.
- [ ] **Step 3: Run both to verify they fail.**
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run both suites.** Expected: green (PHP at baseline).
- [ ] **Step 6: E2E.** Scenario 6 (inbound) already registers 7770001. After that REGISTER, assert `SELECT last_registered_ip FROM sip_accounts WHERE username='7770001'` equals the phone container's IP, and that `POST /api/contacts/status {"usernames":["7770001"]}` returns it.
- [ ] **Step 7: Commit** `feat(monitoring): SIP registrations from FreeSWITCH`.

---

### Task 3: Trunk status and trunk health

**Files:**
- Modify: `python-services/monitoring/fs_monitor.py`
- Modify: `app/Console/Commands/TrunkHealthCheck.php`
- Test: `python-services/tests/test_fs_monitor_trunks.py`, `tests/Feature/FreeSwitch/TrunkHealthCheckTest.php`

**Interfaces:**
- `FsMonitor.is_trunk_available(endpoint) -> bool`: `False` only when the last known gateway state is `DOWN`. `get_trunk_status_map()` returns `endpoint → "Avail" | "Unreachable" | "Unknown"`, from `sofia::gateway_state` events (`Gateway` header = endpoint name, `State`/`Status`) and bootstrapped on connect from `api sofia xmlstatus gateway`.
- `TrunkHealthCheck` keeps its signature, schedule and `health_*` bookkeeping. Only its probe changes: `checkTrunk()` asks `EslClient::api("sofia status gateway {$trunkId}")`. Gateway found and `Status` not `DOWN` → up. Incoming-only trunks (no gateway) → up while `status='active'`, which is what Asterisk's `PJSIPQualify` returned for an existing endpoint. ESL unreachable → leave `health_status` unchanged and log. The AMI connect/login/qualify methods are deleted.

- [ ] **Step 1: Write the failing tests:** Python `test_gateway_down_makes_trunk_unavailable`, `test_unknown_trunk_is_available`, `test_bootstrap_from_xmlstatus` (fixture captured from the container). PHP `TrunkHealthCheckTest`: gateway up → `health_status=up`; gateway `DOWN` → `down` and `health_fail_count` incremented; incoming-only → `up`; ESL throws → unchanged.
- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run both suites.** Green.
- [ ] **Step 5: Commit** `feat(monitoring): trunk status and health from FreeSWITCH gateways`.

---

### Task 4: Mid-call kills over ESL (credit control, blocked resellers)

**Files:**
- Create: `python-services/shared/esl_api.py`
- Modify: `python-services/call_control/outbound_handler.py` (the `rswitch:active_call:{cdr}` metadata gains `"uuid": agi.get_unique_id()`)
- Modify: `python-services/billing/credit_control.py:122-186`, `python-services/billing/tasks.py:221-345`
- Modify: `compose.yaml` (`FS_ESL_*` for `python-worker`, `python-beat`)
- Test: `python-services/tests/test_esl_api.py`, `python-services/tests/test_credit_kill.py`

**Interfaces:**
- `class EslApi` (synchronous, for Celery): `__init__(host: str, port: int, password: str, timeout: float = 5.0)`; `api(command: str) -> str` (one command); `kill(uuids: list[str], cause: str = "ALLOTTED_TIMEOUT") -> int` sends `uuid_kill <uuid> <cause>` for each over **one** connection and returns how many replied `+OK`. Module function `from_settings() -> EslApi`. Single-line commands only; it raises `ValueError` on CR/LF, as the PHP client does.
- `credit_control.check_active_call_balances()` and `tasks.hangup_reseller_calls()` collect `call["uuid"]` instead of `call["channel"]`, call `EslApi.kill(...)`, and keep their summary dicts. An entry without `uuid` is skipped with `logger.warning("... no FreeSWITCH uuid (pre-cutover call) ...")` (Review Focus 3). `_hangup_channel`, `_batch_hangup` and `_batch_hangup_channels` (the AMI code) are deleted.

- [ ] **Step 1: Write the failing tests.** `test_esl_api.py` drives `EslApi` against a local `socketserver` thread that plays FreeSWITCH (auth, then `+OK` / `-ERR no such channel`): `test_kill_uses_one_connection`, `test_kill_counts_only_ok`, `test_multiline_command_rejected`, `test_auth_failure_raises`. `test_credit_kill.py` uses fakeredis-style dict stubs: `test_exhausted_balance_kills_by_uuid`, `test_reseller_block_kills_by_uuid`, `test_metadata_without_uuid_is_skipped_and_logged`.
- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the suite.** Green.
- [ ] **Step 5: E2E scenario 11 (blocked reseller).** Start an answered 30 s call. After 5 s, run `hangup_reseller_calls(<reseller id>)` inside `python-worker`, e.g. `docker compose exec -T python-worker python -c "from billing.tasks import hangup_reseller_calls; print(hangup_reseller_calls(<id>))"`. Assert: the summary reports `hung_up == 1`, the call ends within 3 s (`latest call_end IS NOT NULL`), and `billsec` is 4–7.
- [ ] **Step 6: Commit** `feat(billing): kill calls over ESL for credit control and blocked resellers`.

---

### Task 5: Bill calls that hang up while the engine is down

**Files:**
- Modify: `python-services/call_control/esl_protocol.py` (add `api`)
- Modify: `python-services/call_control/flows.py` (`_publish_cdr`)
- Modify: `python-services/call_control/leg_events.py` (sweep on connect; delete entries)
- Test: `python-services/tests/test_esl_protocol.py`, `python-services/tests/test_flows.py`, `python-services/tests/test_leg_events.py`

**Interfaces:**
- `EslConnection.api(command: str) -> str`: sends `api <command>`, waits for the `api/response` message (not a `command/reply`) and returns its body. Events that arrive meanwhile are queued as `_command` does.
- `_publish_cdr` additionally runs `conn.api(f"uuid_setvar {uuid} api_reporting_hook hash insert/rswitch_cdr/{cdr}/{FIELDS}")`, where `FIELDS` is the literal text `${originate_disposition}|${billmsec}|${duration}|${last_bridge_hangup_cause}|${last_bridge_proto_specific_hangup_cause}|${hangup_cause}|${rtp_audio_in_media_packet_count}|${rtp_audio_out_media_packet_count}|${rtp_audio_in_skip_packet_count}|${rtp_audio_in_quality_percentage}`. `uuid_setvar` stores it unexpanded; FreeSWITCH expands it when the hook runs at the reporting state, after the CDR variables are final. Step 1 must prove this on a real call before anything relies on it.
- `leg_events`: new `parse_hash_dump(text: str) -> dict[str, dict[str, str]]` (cdr → event-shaped `variable_*` dict, from `api hash_dump all rswitch_cdr`; Step 1 captures the real output format) and `async sweep_lost_cdrs(api_call, session_factory) -> int`. The sweep runs once on every listener (re)connect: for each entry, if `_needs_finalising` (Plan 1, `call_end IS NULL`) then `CallEndHandler().handle(VarsConnection(event), session)`; then, in every case, `hash delete/rswitch_cdr/<cdr>`. `finalise_if_lost` (Plan 1) also deletes the entry after its check, so the hash only holds calls the engine has not yet seen end.

- [ ] **Step 1: Prove the mechanism on a real call (spike, results go into a test fixture).** With the e2e fixture up, place an answered 5 s call through a scratch build of `_publish_cdr` that sets the hook. After hangup, run `fs_cli -x 'hash_dump all rswitch_cdr'` and save the output to `tests/fixtures/fs_hash_dump.txt`. It must contain the CDR id and a real billmsec of about 5000. **If the fields come out empty or unexpanded, stop.** Record that in the ledger, and switch to setting the hook with the dialplan `set` app plus escaped `\${...}`; re-test before continuing.
- [ ] **Step 2: Write the failing tests:** `test_api_returns_body_and_keeps_events` (protocol); `test_publish_cdr_sets_reporting_hook` (flows: one `api` call containing `uuid_setvar <uuid> api_reporting_hook hash insert/rswitch_cdr/u1/${originate_disposition}|${billmsec}|`); `test_parse_hash_dump_fixture` (the CDR from Step 1 parses, and `variable_billmsec` is about 5000); `test_sweep_finalises_only_unfinalised_and_always_deletes` (two entries, one already finalised → exactly one `CallEndHandler` call, two `hash delete`s, Review Focus 5); `test_finalise_if_lost_deletes_hash_entry`.
- [ ] **Step 3: Run to verify they fail.**
- [ ] **Step 4: Implement.**
- [ ] **Step 5: Run the suite.** Green.
- [ ] **Step 6: E2E scenario 12 (hang-up during downtime).** Answered call with 8 s talk. At 3 s run `docker compose stop python-api`; wait for SIPp to finish (BYE at 8 s, engine still down); `docker compose start python-api`. Within 20 s, assert the CDR has `call_end` set, `disposition = ANSWERED`, `billsec` 7–9, and `total_cost > 0`, and that `hash_dump all rswitch_cdr` no longer lists it.
- [ ] **Step 7: Commit** `fix(engine): bill calls that hang up while the engine is down`.

---

### Task 6: Live call listening via `mod_audio_stream`

**Files:**
- Modify: `docker/freeswitch/Dockerfile` (build `mod_audio_stream` v1.1.0, commit `fe3af21d3058753e024a43ef7ca54af2077634a0`, TLS off; add `libevent-dev`/`libevent-2.1-7` and `cmake`)
- Modify: `docker/freeswitch/conf/autoload_configs/modules.conf.xml` (`mod_audio_stream`)
- Create: `python-services/monitoring/fs_listen.py`
- Modify: `python-services/main.py` (`/ws/listen` uses `fs_listen.start_stream`; new route `/ws/fs-audio/{stream_id}`; stop starting `AudioSocketServer`)
- Test: `python-services/tests/test_fs_listen.py`

**Interfaces:**
- `fs_listen.deinterleave(frame: bytes) -> tuple[bytes, bytes]`: stereo L16 (little-endian, 2 bytes per sample, L/R interleaved) → (left mono, right mono). A trailing partial sample is dropped.
- `async start_stream(esl_api_call, caller_uuid: str, stream_id: str) -> None`: `uuid_audio_stream <caller_uuid> start ws://<engine>:8000/ws/fs-audio/<stream_id>?token=<listen_stream_secret> stereo 8k`. Caller audio goes to the left channel, callee to the right. `async stop_stream(esl_api_call, caller_uuid) -> None`: `uuid_audio_stream <caller_uuid> stop`.
- The `/ws/fs-audio/{stream_id}` handler: closes with 4401 unless `token` matches `listen_stream_secret` (constant-time compare, empty secret refuses). It maps `stream_id` to the listen session through `ListenSessionManager` (the session's `left_uuid` is the stream id, `right_uuid` its `"-R"` twin), deinterleaves each binary frame, and calls `on_audio(left_uuid, left)` and `on_audio(right_uuid, right)`. When FreeSWITCH closes the socket because the call ended, it calls `end_from_call(session_id)`, exactly as the AudioSocket close did. The "writer" registered via `on_connect` is an object whose `close()` spawns `stop_stream`, so `teardown` stops the fork rather than the call (Review Focus 4).
- `get_call_legs(linked_id)` (Task 1) provides the caller leg's `unique_id` (its FreeSWITCH UUID).

- [ ] **Step 1: Write the failing tests:** `test_deinterleave_splits_channels` (`b"\x01\x00\x02\x00\x03\x00\x04\x00"` → `(b"\x01\x00\x03\x00", b"\x02\x00\x04\x00")`); `test_deinterleave_drops_partial_sample`; `test_bad_token_rejected` and `test_empty_secret_refuses_all` (handler function tested directly with a fake ws); `test_frames_reach_both_sides_with_markers` (fake browser ws receives `SIDE_LEFT+left` and `SIDE_RIGHT+right`); `test_stream_close_ends_session_once` (two close paths → one `call_ended`, one audit row); `test_teardown_stops_stream_not_call` (the fake ESL sees `uuid_audio_stream … stop` and never `uuid_kill`).
- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement**, including the image change. Rebuild: `docker compose build freeswitch && docker compose up -d --force-recreate freeswitch`; `fs_cli -x 'show modules' | grep -c mod_audio_stream` must print `1` or more.
- [ ] **Step 4: Run the suite.** Green.
- [ ] **Step 5: E2E scenario 13 (listen).** During an answered 10 s call, mint a listen token with `shared.listen_auth` inside `python-api` for that call's `linked_id`. Connect a Python websockets client to `/ws/listen?token=…` for 3 s. Assert it received `{"type":"listening","stereo":true}` and at least 50 binary frames carrying **both** side markers. Then close the client and assert the call is still up (`show channels count` > 0) and its CDR ends `ANSWERED` with full billsec.
- [ ] **Step 6: Commit** `feat(monitoring): live call listening via mod_audio_stream`.

---

### Task 7: Stop starting Asterisk-facing code; final e2e

**Files:**
- Modify: `python-services/main.py` (remove AMI connect, `AudioSocketServer` start, `asterisk_ami` health key)
- Modify: `compose.yaml` (`ASTERISK_AMI_*` env removed from `python-api`)
- Test: `python-services/tests/test_celery_app_imported_in_main.py` (extend)

**Interfaces:**
- Consumes everything above. After this task the engine never opens a connection to port 5038 or listens for AudioSocket.

- [ ] **Step 1: Write the failing test** `test_main_does_not_start_asterisk_code`: `main.py` source contains no `get_ami_listener`, `AudioSocketServer(` or `start_agi_server`.
- [ ] **Step 2: Run to verify it fails.**
- [ ] **Step 3: Remove them.**
- [ ] **Step 4: Full verification.** Python suite green; PHP at baseline; `docker/sipp/run-e2e.sh` all scenarios pass on two consecutive runs; `docker compose logs python-api | grep -ci "AMI\|panoramisk"` after a fresh start is `0`.
- [ ] **Step 5: Commit** `chore(engine): stop starting Asterisk AMI and AudioSocket code`.
