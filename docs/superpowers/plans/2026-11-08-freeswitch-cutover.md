# FreeSWITCH Broadcast, Installer and RG Cutover Implementation Plan (Plan 3 of 3)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Finish the move to FreeSWITCH. Voice broadcast dials through FreeSWITCH. The installer builds and configures FreeSWITCH instead of Asterisk. Asterisk code and config leave the repo. A tested runbook and scripts replace Asterisk with FreeSWITCH on RG in one window, with a rollback and a post-cutover billing reconciliation.

**Architecture:** Broadcast keeps its Celery dispatcher and its call handler. The `.call` spool file becomes an ESL `bgapi originate` whose answered leg lands in the engine's ESL server (`rswitch_script=broadcast_call`), where a new `flows.run_broadcast` runs the unchanged `BroadcastCallHandler`. The installer gets one shared FreeSWITCH library (`installer/lib/freeswitch.sh`): a source build with the same pinned refs as `docker/freeswitch/Dockerfile`, and config copied from `docker/freeswitch/conf`, which stays the single source of truth. The RG cutover is a runbook plus three scripts (snapshot, preflight, rollback). This plan **writes and rehearses them in Docker; it does not execute the cutover on RG.** That happens in a window you schedule and approve.

**Tech Stack:** FreeSWITCH 1.10.12 + sofia-sip 1.13.17 + mod_bcg729 + mod_audio_stream v1.1.0 (as in the Dockerfile), Ubuntu 24.04 (RG), bash installers, Python engine, Laravel 12.

**Spec:** `~/.claude/projects/-Users-mgrnahid-projects-SarkarCom-rSwitch/memory/project_freeswitch_migration.md`; Plans 1 and 2 in `docs/superpowers/plans/`; `docs/freeswitch/e2e-results.md`. RG facts below were read live on 2026-11-08.

## Roadmap

| Plan | Scope | Status |
|---|---|---|
| 1 — Core call path | Call flows, directory, trunks, CDRs | Merged (`355e333`) |
| 2 — Monitoring + blockers | Active Calls, registrations, trunk health, listening, credit kills, restart-gap billing | Merged (`0e38528`) |
| **3 — Broadcast, installer, cutover (this plan)** | Broadcast via originate; installer; delete Asterisk; RG runbook + reconciliation | — |

## Global Constraints

- **RG (`123.136.31.91`), read 2026-11-08:**
  - System: Ubuntu 24.04.3, 40 CPU, 62 GB RAM, 63 GB free.
  - Interfaces: `eno1` 123.136.31.91/29 (phones), `eno2` 10.246.31.4/29 (carrier). Carrier route `10.243.0.0/16 via 10.246.31.1 dev eno2`.
  - Asterisk `20.6.0~dfsg…-2build5` from Ubuntu packages; units `asterisk`, `nginx`, `mysql`, `redis-server`, `supervisor`, `fail2ban`, `php8.3-fpm` are all enabled and active.
  - Supervisor programs: `rswitch-api` (uvicorn 127.0.0.1:8001, 1 worker), `rswitch-celery` (queues `billing,monitoring,broadcast`, `-c 12`), `rswitch-celery-beat`, plus three PHP programs.
  - fail2ban jails: `asterisk`, `asterisk-messages`, `asterisk-pjsip`, `nginx-botsearch`, `nginx-http-auth`, `recidive`, `sshd`.
  - Spool dirs `/var/spool/asterisk/recording` and `/var/spool/asterisk/voicebroadcast` are empty (4 KB).
  - Python deps: **kombu 5.6.2** with redis 5.2.1 (its worker runs).
- **RG is live** (Asterisk active). Nothing in this plan changes RG except Task 6's optional read-only preflight, and that runs only with your explicit go-ahead at execution time.
- FreeSWITCH on bare metal: runs as user `freeswitch`. Env as in `docker/freeswitch/docker-entrypoint.sh`, set by the systemd unit: `FS_INTERNAL_IP=123.136.31.91`, `FS_EXTERNAL_IP=10.246.31.4`, both ports 5060; `ENGINE_ESL_ADDR=127.0.0.1:8084`; `FREESWITCH_XML_URL=http://127.0.0.1:8001/freeswitch/xml`.
- Engine env on RG (written to `python-services/.env`): `ENGINE_ESL_HOST=127.0.0.1`, `ENGINE_WS_BASE=ws://127.0.0.1:8001`, `FS_ESL_HOST=127.0.0.1`, plus generated `FS_ESL_PASSWORD`, `FS_XML_SECRET`, `LISTEN_STREAM_SECRET`. Laravel `.env`: `FREESWITCH_ESL_*`, `FREESWITCH_GATEWAY_DIR=/etc/freeswitch/sip_profiles/external`, `RECORDING_PATH=/var/spool/rswitch/recording`, `BROADCAST_VOICE_PATH=/var/spool/rswitch/voicebroadcast`.
- Directory ownership, mode 2750, files 0640:
  - `/etc/freeswitch/sip_profiles/external`: `www-data:freeswitch` (Laravel writes, FreeSWITCH reads).
  - `/var/spool/rswitch/recording`: `freeswitch:www-data`.
  - `/var/spool/rswitch/voicebroadcast`: `www-data:freeswitch`.
- Changing a Sofia profile parameter needs `sofia profile <name> restart` (`rescan` only adds gateways). Measured in Plan 2.
- The `ps_*` tables stay in the database, unused. Dropping them is irreversible and out of scope.
- Installer support for FreeSWITCH: Debian 12 and Ubuntu 22.04/24.04 (apt). RHEL-family installs stop with a clear "FreeSWITCH install not supported on <os>" message (a ruling; see Review Focus 5).
- Tests: Python `cd python-services && venv/bin/pytest -q -p no:warnings`; PHP `docker compose exec -T laravel.test php artisan test` (10 pre-existing Auth failures); E2E `docker/sipp/run-e2e.sh`. Never push.

## Review Focus

1. **Survey DTMF**: a callee pressing a digit during a survey question must be recorded in `broadcast_numbers.survey_response`. Silence must record `null` after the configured retries. Pinned in Task 1 (e2e scenario 14 sends RFC 2833 DTMF).
2. **Broadcast concurrency and pacing**: `max_concurrent` and the 0.3 s pacing are preserved. A number that never answers ends `failed` with `error_reason='No answer after retries'` via the existing sweep, not stuck `queued` forever. Pinned in Task 1.
3. **Installer idempotence**: re-running the FreeSWITCH install on a machine that already has it must not rebuild unnecessarily or wipe gateways and recordings. Pinned in Task 3 (second run in the container rehearsal).
4. **Rollback really restores calls**: `rollback.sh` must bring Asterisk back with its config and `ps_*` data. Rehearsed in Task 6 in an Ubuntu 24.04 container with Asterisk from apt.
5. **Unsupported OS**: an installer run on AlmaLinux must stop before changing anything, with a clear message rather than a half-built switch. Pinned in Task 3.

---

### Task 1: Voice broadcast through FreeSWITCH

**Files:**
- Modify: `python-services/broadcast/tasks.py` (`_write_call_file` → `_originate`)
- Modify: `python-services/broadcast/formatting.py` (`build_call_file_content` → `build_originate_command`)
- Modify: `python-services/call_control/esl_protocol.py` (`stream_file`, `get_data`; voice-path rule)
- Modify: `python-services/call_control/connection.py` (protocol gains `stream_file`, `get_data`)
- Modify: `python-services/call_control/flows.py` (`run_broadcast`), `python-services/call_control/esl_server.py` (dispatch `broadcast_call`)
- Modify: `python-services/shared/config.py` (`voice_path: str = "/var/spool/rswitch/voicebroadcast"`), `config/services.php` (`asterisk.voice_path` → `voice.path`, default `/var/spool/rswitch/voicebroadcast`), `app/Services/VoiceFileService.php` (reads the new key)
- Modify: `compose.yaml` (`rswitch-voice` volume on `freeswitch`, `laravel.test`, `python-worker`)
- Create: `docker/sipp/uas_answer_dtmf1.xml` (answers, sends RFC 2833 digit `1` after 3 s using SIPp's `dtmf_2833_1.pcap`)
- Test: `python-services/tests/test_broadcast_originate.py`, extend `tests/test_esl_protocol.py`, `tests/test_flows.py`; e2e scenario 14

**Interfaces:**
- `build_originate_command(number, broadcast, dial_string, *, outgoing_trunk_id, reseller_id, engine_esl_addr) -> str`: `originate {<vars>}<dial_string> &socket(<engine_esl_addr> async full)`. The `<vars>` are `rswitch_script=broadcast_call`, `BROADCAST_ID`, `BROADCAST_NUMBER_ID`, `BROADCAST_TYPE`, `BROADCAST_CALLEE`, `RSWITCH_USER_ID`, `RSWITCH_SIP_ACCOUNT_ID`, `RSWITCH_OUTGOING_TRUNK_ID`, `RSWITCH_RESELLER_ID` (empty when none), `originate_timeout=<ring_timeout or 30>`, `originate_retries=<retry_attempts or 0>`, `originate_retry_sleep_ms=<retry_delay*1000 or 60000>`, `origination_caller_id_number=<caller id>`. Every value is a safe token (`[A-Za-z0-9+_.-]`), otherwise `UnsafeDialTarget`. **`VOICE_FILE` and `SURVEY_CONFIG` are not passed** (JSON cannot go in a `{}` block).
- `_originate(esl, number, broadcast, dial_string, outgoing_trunk_id, reseller_id) -> bool` in `broadcast/tasks.py`: sends `bgapi <command>` via `shared.esl_api.EslApi.api`; `True` on a `+OK Job-UUID` reply. Status, concurrency and pacing logic around it is unchanged. The dispatcher opens one `EslApi` connection per broadcast run.
- `flows.run_broadcast(conn, session)`: loads `voice_files.file_path_asterisk` and `broadcasts.survey_config` for `BROADCAST_ID` and sets local `VOICE_FILE` and `SURVEY_CONFIG`. Then `answer`, `sleep 500` (was `Answer` + `Wait(0.5)`), `BroadcastCallHandler().handle(conn, session)` unchanged, then `hangup`. No `finish()`: broadcast CDRs are written by the handler itself, as before.
- `EslConnection.stream_file(path: str) -> None`: `playback <voice_file_path(path)>`. `EslConnection.get_data(path: str, timeout_ms: int, max_digits: int) -> str`: `play_and_get_digits <max_digits> <max_digits> 1 <timeout_ms> # <file> silence_stream://250 rswitch_dtmf \d+`, then returns `channel_vars["variable_rswitch_dtmf"]` or `""`.
- `voice_file_path(raw: str) -> str` (esl_protocol):
  - a legacy prefix `/var/spool/asterisk/voicebroadcast/` is replaced by `settings.voice_path`;
  - a relative name gets `settings.voice_path/` prepended;
  - `.wav` is added when there is no extension.

- [ ] **Step 1: Write the failing tests:**
  - `test_originate_command_carries_ids_not_json` (exact string for a fixture broadcast and number);
  - `test_unsafe_value_refused` (a callee of `880,sofia/gateway/x/1`);
  - `test_retries_and_timeout_mapped` (`retry_attempts=2, ring_timeout=25, retry_delay=60` → `originate_retries=2,originate_timeout=25,originate_retry_sleep_ms=60000`);
  - `test_dispatcher_uses_bgapi_and_paces` (fake `EslApi`, `time.sleep` patched: three numbers give three `bgapi originate …` calls and statuses `queued`);
  - protocol: `test_get_data_returns_collected_digits`, `test_get_data_timeout_returns_empty`, `test_voice_file_path_rules` (three cases above);
  - flows: `test_run_broadcast_loads_voice_and_survey_from_db`, `test_run_broadcast_answers_waits_then_hands_to_handler`.
- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement**, plus the Laravel config key and the compose volume. `uas_answer_dtmf1.xml` is `uas_answer.xml` with `<nop><action><exec play_pcap_audio="/usr/share/sip-tester/dtmf_2833_1.pcap"/></action></nop>` after a 3 s pause.
- [ ] **Step 4: Run the Python and PHP suites.** Green, PHP at baseline.
- [ ] **Step 5: E2E scenario 14.** The fixture gains a voice file (8 kHz WAV, 2 s, in the voice volume) and two broadcasts for the test client, run via `broadcast.tasks.process_broadcast.delay(id)` in `python-worker`:
  - (a) simple, one number, carrier `uas_answer.xml` → the number ends `completed`, the broadcast `completed`, one CDR, `total_cost > 0`;
  - (b) survey v2, one question with options `{"1": "yes"}`, carrier `uas_answer_dtmf1.xml` → `survey_response = '{"q1": "1"}'`;
  - (c) simple, carrier `uas_noanswer.xml` with `ring_timeout=5, retry_attempts=0` → the number is not `completed`. Run the existing sweep `broadcast.tasks.cleanup_stuck_broadcast_numbers` and assert `failed` with `error_reason = 'No answer after retries'` (Review Focus 2).
- [ ] **Step 6: Commit** `feat(broadcast): dial voice broadcasts through FreeSWITCH originate`.

---

### Task 2: Celery dependencies match production

**Files:** Modify `python-services/requirements.txt`. Test: Docker rebuild plus a worker start.

- [ ] **Step 1:** Change `kombu==5.4.2` to `kombu==5.6.2` (RG's working version) in a scratch build; `docker compose build python-api`, recreate `python-worker`, `python-beat`.
- [ ] **Step 2: Verify.** `docker compose logs python-worker | grep -c VersionMismatch` → `0`; `celery inspect registered` lists `billing.credit_control.check_balances`; e2e scenario 11 passes.
- [ ] **Step 3:** If either check fails, keep `5.4.2` and ledger it (RG then needs `pip install kombu==5.4.2` at cutover, which goes into the runbook). Otherwise commit `chore(deps): pin kombu to the version production runs (5.6.2)`.

---

### Task 3: Installer — FreeSWITCH instead of Asterisk

**Files:**
- Create: `installer/lib/freeswitch.sh` with functions `fs_check_supported_os`, `fs_install_build_deps`, `fs_build_from_source`, `fs_install_config <repo_root>`, `fs_install_systemd_unit`, `fs_setup_dirs`, `fs_write_env`
- Create: `installer/templates/freeswitch.service.template`, `installer/templates/fail2ban-freeswitch.conf.template`
- Modify: `installer/install.sh` (replace `setup_asterisk_cli_access`, `install_asterisk`, `configure_odbc`, `configure_asterisk` with calls into the library; `configure_firewall`, `configure_supervisor`, `save_credentials`, `configure_monitoring`), `installer/install-engine.sh` (same), `installer/install-app.sh` (Asterisk references only), `installer/update.sh`, `installer/uninstall.sh`, `installer/troubleshoot.sh`, `installer/templates/{logrotate.conf,journald.conf,mysql-tuning.cnf}.template`, `installer/templates/{rswitch-backup,rswitch-monitor,rswitch-status,rswitch-disk-guard}.sh`
- Delete: `installer/templates/asterisk/`, `installer/templates/fail2ban-asterisk.conf.template`
- Create: `installer/tests/rehearse-freeswitch-install.sh`

**Interfaces:**
- `fs_build_from_source`:
  - reads the pinned refs from `docker/freeswitch/Dockerfile`'s `ARG` lines, so there is one place to bump versions;
  - is idempotent: skips the build when `/usr/local/freeswitch/bin/freeswitch -version` already reports `1.10.12` and all of `mod_bcg729.so`, `mod_audio_stream.so` and `mod_xml_curl.so` exist.
- `fs_install_config`:
  - copies `docker/freeswitch/conf/*` to `/etc/freeswitch/`, excluding `tls/`;
  - never touches existing `sip_profiles/external/*.xml` gateway files;
  - copies sounds to `/usr/share/freeswitch/sounds/rswitch/`.
- Systemd unit:
  - `User=freeswitch`, with `Environment=` lines for every variable `docker-entrypoint.sh` defaults;
  - `ExecStart=/usr/local/freeswitch/bin/freeswitch -nonat -nf -nc -conf /etc/freeswitch -log /var/log/freeswitch -db /var/lib/freeswitch/db -sounds /usr/share/freeswitch/sounds`;
  - `LimitNOFILE=100000`.
- Firewall:
  - 5060/udp+tcp on both IPs and RTP 10000–40000/udp, as today;
  - 8021 and 8084 refused from outside (localhost only).
- fail2ban jail `freeswitch`: filter `\[WARNING\] sofia_reg\.c:\d+ SIP auth failure \(REGISTER\) on sofia profile '\S+' for \[.*\] from ip <HOST>`. The exact line format is captured from the Docker FreeSWITCH log in Step 1.

- [ ] **Step 1: Capture the fail2ban line.** Send a wrong-password REGISTER (SIPp) to the Docker FreeSWITCH. Save the matching log line to `installer/tests/fixtures/fs_auth_failure.log`. Write `installer/tests/test_fail2ban_filter.sh`: runs `fail2ban-regex` (inside an `ubuntu:24.04` container with fail2ban) against the fixture and expects 1 match.
- [ ] **Step 2: Write the rehearsal** `rehearse-freeswitch-install.sh`. In a fresh `ubuntu:24.04` container with the repo mounted, it sources `installer/lib/freeswitch.sh` and runs `fs_check_supported_os`, `fs_install_build_deps`, `fs_build_from_source`, `fs_setup_dirs` and `fs_install_config`. It then starts FreeSWITCH in the foreground and requires `fs_cli -x 'sofia status'` → 2 profiles `RUNNING` and `show modules` to include `mod_audio_stream`, `mod_bcg729` and `mod_xml_curl`. It then runs the whole sequence a **second time** and requires: no rebuild (log line `already built`), a planted `sip_profiles/external/trunk-both-9.xml` still present, and a planted recording still present (Review Focus 3). It also runs `fs_check_supported_os` in an `almalinux:9` container and expects exit code 3 plus the message, with nothing installed (Review Focus 5).
- [ ] **Step 3: Run it to verify it fails** (library missing).
- [ ] **Step 4: Implement** the library, templates and installer edits.
- [ ] **Step 5: Run the rehearsal and the filter test.** Both pass. `bash -n` on every installer script. `grep -rniE "asterisk|pjsip|odbc" installer/` returns nothing except the rollback script of Task 6 and a comment in `uninstall.sh` that removes leftovers.
- [ ] **Step 6: Commit** `feat(installer): build and configure FreeSWITCH instead of Asterisk`.

---

### Task 4: Remove Asterisk from the codebase

**Files:**
- Delete:
  - Python: `call_control/agi_server.py`, `agi_protocol.py`, `monitoring/ami_listener.py`, `shared/audiosocket_protocol.py`, and the `AudioSocketServer` class in `monitoring/listen_manager.py`.
  - Tests: `test_call_direction.py`, `test_get_call_legs.py`, `test_originate_chanspy.py`, `test_spy_channel_filter.py`, `test_audiosocket_protocol.py`; the `panoramisk` stub in `conftest.py`; `panoramisk` in `requirements.txt`.
  - Repo: `docker/asterisk/`; the `asterisk` service in `compose.yaml`; `app/Services/Agi/`, plus any `agi:*` Artisan command and its registration; `config/services.php` `ami` and `asterisk` blocks.
- Modify: `AgiConnection` users become `CallConnection`; the type hints in all `*_handler.py` files; `CLAUDE.md` ("Docker Services", "SIP Provisioning", "Asterisk Realtime Tables", the `docker exec rswitch-asterisk-1 …` command → `docker compose exec freeswitch fs_cli -x 'sofia status'`)
- Test: `python-services/tests/test_no_asterisk_left.py`

**Interfaces:** none new. Every handler imports `CallConnection` from `call_control.connection`.

- [ ] **Step 1: Write the failing test** `test_no_asterisk_left.py`:
  - walks `python-services/` (excluding `venv`, `tests/fixtures`) and asserts no file imports `agi_protocol`, `agi_server`, `ami_listener` or `panoramisk`;
  - asserts `compose.yaml` has no `asterisk:` service;
  - asserts `config/services.php` has no `'ami'` key;
  - asserts `docker/asterisk` does not exist.
- [ ] **Step 2: Run to verify it fails.**
- [ ] **Step 3: Delete and rewire.**
- [ ] **Step 4: Full verification.** Python suite green; PHP at baseline; `docker compose up -d --remove-orphans` starts no Asterisk; `docker/sipp/run-e2e.sh` all scenarios pass twice; `grep -rliE "asterisk" app config routes python-services --include=*.py --include=*.php` lists only comments that explain history. Review each hit and remove the stale ones.
- [ ] **Step 5: Commit** `chore: remove Asterisk code, config and Docker service`.

---

### Task 5: Post-cutover billing reconciliation tool

**Files:**
- Create: `python-services/scripts/reconcile_carrier.py`
- Create: `python-services/tests/fixtures/carrier_cdrs_sample.csv`
- Test: `python-services/tests/test_reconcile_carrier.py`

**Interfaces:**
- `load_carrier_csv(path) -> list[CarrierCall]` (`callee`, `start: datetime`, `billsec: int`).
- `match_calls(ours: list[OurCall], theirs: list[CarrierCall], tolerance_s: int = 5) -> list[Pair]`: pairs by normalised callee (the engine's `normalize_bd_msisdn`) and start within tolerance, nearest first, each used once.
- `summarise(pairs) -> dict` with keys `matched`, `only_ours`, `only_carrier`, `diff_histogram` (carrier − ours billsec → count), `share_plus_one`, `minutes_ours`, `minutes_carrier`.
- CLI: `python scripts/reconcile_carrier.py --carrier <csv> --from <ts> --to <ts> [--trunk 4]`. Reads our answered CDRs for that window and trunk (always bounded by `call_start`) and prints the summary as JSON.
- Pass rule printed with the report: Asterisk-era calibration had carrier = ours + 1 s on 89 % of calls (memory, `e4583ed`). After cutover the expected value is again `share_plus_one ≥ 0.85`. Otherwise `cost_basis.py`'s +1 needs re-tuning (a decision for you, not this tool).

- [ ] **Step 1: Write the failing tests:**
  - `test_matches_within_tolerance_and_nearest_first`;
  - `test_each_call_used_once`;
  - `test_msisdn_normalised_before_matching` (`01711…` vs `8801711…`);
  - `test_histogram_and_plus_one_share` (fixture: 9 pairs at +1, 1 at 0 → `share_plus_one == 0.9`);
  - `test_unmatched_reported_both_sides`.
- [ ] **Step 2: Run to verify they fail.**
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run the suite.** Green.
- [ ] **Step 5: Commit** `feat(billing): carrier CDR reconciliation for the FreeSWITCH cutover`.

---

### Task 6: RG cutover runbook, scripts and rehearsal

**Files:**
- Create: `installer/cutover/snapshot-asterisk.sh`, `installer/cutover/preflight.sh`, `installer/cutover/rollback.sh`
- Create: `docs/freeswitch/rg-cutover-runbook.md`
- Create: `installer/tests/rehearse-cutover.sh`

**Interfaces:**
- `snapshot-asterisk.sh <dir>` writes:
  - `etc-asterisk.tgz`, `asterisk-packages.txt` (`dpkg -l 'asterisk*'`, exact versions);
  - `ps-tables.sql` (`mysqldump` of the five `ps_*` tables plus `trunks`, `sip_accounts`);
  - `env-laravel.txt` and `env-engine.txt` (keys only, values redacted);
  - `supervisor.conf`, `fail2ban-jails.txt`, `ip-routes.txt`, `SHA256SUMS`.
  It is read-only on the system.
- `preflight.sh` checks, with exit code = number of failed checks:
  - FreeSWITCH built (version, modules);
  - `/etc/freeswitch` rendered and `fs_cli` reachable (if running);
  - engine `.env` has every key in Global Constraints;
  - the engine's DB user has the needed grants (from `SHOW GRANTS`): SELECT on `sip_accounts`, `users`, `trunks`; UPDATE on `sip_accounts (last_registered_at, last_registered_ip)` and `call_records`;
  - `trunks.from_domain` set for every trunk whose `ps_endpoints.from_domain` is set;
  - ports 5060/8021/8084 free of non-FreeSWITCH listeners;
  - kombu version as Task 2 decided;
  - disk space ≥ 5 GB.
- `rollback.sh <snapshot dir>`:
  1. stops and disables FreeSWITCH;
  2. `apt-get install -y` the exact Asterisk versions in `asterisk-packages.txt`;
  3. restores `/etc/asterisk` from the tarball and the `ps_*` tables from `ps-tables.sql`;
  4. restores the previous engine and Laravel `.env` from `.env.pre-freeswitch` backups;
  5. checks out the pre-cutover git tag `pre-freeswitch-cutover` of the app;
  6. restarts `asterisk` and supervisor.

  It prints each step and stops on the first failure.
- Runbook sections, each with exact commands and expected output:
  1. **Before the window:** build FreeSWITCH on RG with `fs_build_from_source` (the switch keeps running; 30–40 min with `-j40`); run `snapshot-asterisk.sh`; run `preflight.sh`; tag the deployed app `pre-freeswitch-cutover`; set `trunks.from_domain='10.246.31.4'` for trunk 4.
  2. **Window, target ≤ 30 min, at the 02:00–05:00 traffic trough (~0.09 calls/s, from memory):** deploy the app at the new master (the existing SCP/`sudo cp` path); write the new env keys; `systemctl stop asterisk && systemctl disable asterisk`; `apt-get purge -y 'asterisk*'`; `fs_install_config` / `fs_install_systemd_unit` / `systemctl enable --now freeswitch`; `supervisorctl restart rswitch-api rswitch-celery rswitch-celery-beat`; `php artisan migrate --force`; `php artisan tinker --execute="app(App\Services\TrunkProvisioningService::class)->provisionAll();"` (what the admin Trunks page's re-provision button calls; there is no Artisan command); swap the fail2ban jails.
  3. **Go/no-go checks (10 min):**
     - `sofia status` shows 2 RUNNING and `trunk-both-4` UP;
     - phones re-registering: `sofia status profile internal reg` count is climbing towards the ~4,000 seen in `ps_contacts` before;
     - one test call each way via a test SIP account and DID;
     - Active Calls page shows them;
     - CDRs `ANSWERED` with billsec and `total_cost`;
     - `fail2ban-client status freeswitch`.
  4. **No-go → `rollback.sh`.** The decision deadline is 20 min after Asterisk was stopped.
  5. **After:** run `reconcile_carrier.py` daily for 3 days against the carrier's CDRs; watch the Call Quality report (MES is now FreeSWITCH's quality %, jitter/RTT are NULL); review the deferred minors from Plans 1 and 2.
- `rehearse-cutover.sh`: in an `ubuntu:24.04` container with MySQL (compose network) it:
  1. installs Asterisk from apt and loads a `ps_*` sample;
  2. runs `snapshot-asterisk.sh`;
  3. runs the FreeSWITCH install (Task 3 library), `preflight.sh` (expects 0 failures with the sample), purges Asterisk and starts FreeSWITCH;
  4. runs `rollback.sh` and requires `asterisk -rx 'core show version'` to report the snapshotted version and the `ps_*` row counts to match the snapshot (Review Focus 4).

- [ ] **Step 1: Write the failing rehearsal** `rehearse-cutover.sh`. Run it: fails (scripts missing).
- [ ] **Step 2: Implement the three scripts.**
- [ ] **Step 3: Run the rehearsal until it passes end to end**, twice.
- [ ] **Step 4: Write the runbook** with the exact commands that passed in the rehearsal and the expected outputs, plus the timing measured for each phase.
- [ ] **Step 5 (needs your explicit go-ahead at execution time; skip otherwise): read-only checks on RG.** Run `snapshot-asterisk.sh /root/fs-cutover-snapshot` and `preflight.sh` on RG. Neither changes the running switch. Record the preflight failures (expected: FreeSWITCH not built yet, new env keys absent) in the runbook as the pre-window to-do list.
- [ ] **Step 6: Commit** `docs(cutover): RG FreeSWITCH cutover runbook, snapshot/preflight/rollback scripts`.
