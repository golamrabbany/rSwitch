# FreeSWITCH Core Call Path Implementation Plan (Plan 1 of 3)

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Replace Asterisk with FreeSWITCH as rSwitch's switch, keeping every routing, billing and CDR rule in the Python engine unchanged, and prove it with real SIP calls in Docker.

**Architecture:** FreeSWITCH hands every call to the Python engine over an **ESL outbound socket** (one TCP connection per call, like FastAGI today). A new `EslConnection` implements the same interface the handlers already call on `AgiConnection`, so `outbound_handler`, `inbound_handler`, `transit_handler`, `forward_handler`, `call_end_handler` and `leg_qos_handler` keep their logic. The branching that lives in `extensions.conf` today (reject / internal / dial / failover / forward) moves into a small Python flow runner, because FreeSWITCH's XML dialplan cannot branch on variables set after it starts. SIP accounts are served to FreeSWITCH by the engine via `mod_xml_curl` straight from `sip_accounts`, so the five `ps_*` tables go away. Trunks become Sofia gateways written as XML files by Laravel.

**Tech Stack:** FreeSWITCH 1.10.12 (built from source, plus sofia-sip 1.13.17 and mod_bcg729), Python 3 asyncio + FastAPI (existing engine), Laravel 12 (existing), Docker Compose, SIPp 3.6 for end-to-end calls.

**Spec:** This plan plus `~/.claude/projects/-Users-mgrnahid-projects-SarkarCom-rSwitch/memory/project_freeswitch_migration.md` (decision record, 2026-11-08). The behaviour to preserve is defined by `docker/asterisk/conf/extensions.conf`, which is identical to live RG's `/etc/asterisk/extensions.conf` except for one comment (verified 2026-11-08).

## Roadmap (this is Plan 1)

| Plan | Scope | Ends with |
|---|---|---|
| **1 — Core call path (this plan)** | FreeSWITCH container, SIP directory, trunks, ESL adapter, call flows, CDR and RTP quality capture, recording | Outbound, inbound, transit and forwarded calls work in Docker with correct CDRs |
| 2 — Monitoring | ESL event listener replacing `ami_listener.py` (Active Calls, `last_registered_at`, trunk status, `mark_call_rejected`), live listening (ChanSpy → `eavesdrop`; needs an audio-streaming spike), `TrunkHealthCheck`, SIP registration status pages | Admin and reseller panels show live state from FreeSWITCH |
| 3 — Broadcast, installer, cutover | Voice broadcast `.call` spool → ESL `originate`; installer builds FreeSWITCH; remove Asterisk from Docker and installer; RG cutover runbook (snapshot, uninstall Asterisk 20.6, install FreeSWITCH, carrier checks, post-cutover billing reconciliation) | RG runs FreeSWITCH only |

Asterisk stays in the repo until Plan 3. Nothing in this plan touches RG.

## Global Constraints

- RG facts to preserve (queried 2026-11-08): one trunk `trunk-both-4`, carrier IP `10.246.31.4`, `from_domain=10.246.31.4` (set by hand on `ps_endpoints`, not in `trunks`), codecs `g729,alaw,ulaw`; 4,002 SIP accounts, **all** `auth_type=password`.
- Phones and the carrier arrive on different RG interfaces (`123.136.31.91` public, `10.246.31.4` carrier VLAN), so FreeSWITCH uses **two Sofia profiles**: `internal` (phones) and `external` (trunks), each with its own `sip-ip`/`rtp-ip`. Both on port 5060 on RG. In Docker: internal 5060, external 5080.
- Trunk gateway names stay `trunk-{direction}-{id}` (the existing `TrunkProvisioningService::trunkId()` and the `_ep()` helper in `outbound_handler.py`).
- SIP account codec stays `SipProvisioningService::DEFAULT_CODEC` (ulaw → FreeSWITCH `PCMU`). Do not "fix" the g729 handset 488 issue in this plan; same behaviour.
- `billsec` keeps Asterisk semantics: whole seconds from answer to hangup, truncated (`floor(billmsec/1000)`). The +1s carrier round-up in `billing/cost_basis.py` stays untouched.
- `CDR_UUID` must reach the trunk leg as a channel variable named `CDR_UUID`; the trunk leg is tagged `rswitch_leg=trunk`.
- Recordings: `{RECORDING_PATH}/{CDR_UUID}.wav`, recording only while bridged. Default `RECORDING_PATH=/var/spool/rswitch/recording` in both Laravel (`config/filesystems.php`) and the engine.
- Engine ESL listener: `127.0.0.1:8084`. FreeSWITCH inbound ESL: port 8021, password from env `FREESWITCH_ESL_PASSWORD`.
- FreeSWITCH directory domain: env `FREESWITCH_DOMAIN`, default `rswitch.local`.
- Python tests: `cd python-services && venv/bin/pytest <path> -v`. PHP tests: `/opt/homebrew/bin/php vendor/bin/phpunit --filter <Name>` (MAMP's PHP 8.2 is too old).
- Never push. Commit per task.

## Review Focus

1. **Disposition drift**: RG's last 30 days show these cause→disposition pairs: `16→ANSWERED/NO ANSWER`, `17→BUSY`, `19→NO ANSWER`, `127→CANCEL`, `31→FAILED`, `1/3/18/20/21/28/34/44/57→FAILED`. Reports and the ASR page depend on them. The FreeSWITCH mapping must produce the same disposition for the same real-world outcome; caller-cancel must still read `CANCEL` with cause `127`. Pinned in Task 2.
2. **Ring-time accuracy**: `duration` is ring+talk measured from the start of the dial attempt, not from channel creation (routing time must not inflate it). Pinned in Task 5.
3. **Handler raising mid-call**: if a handler throws, the caller hears `an-error-has-occurred` and the call ends; the engine must not leave the channel parked forever. Pinned in Task 5.
4. **Trunk leg stats on failover**: when the primary trunk fails and failover answers, both trunk legs carry the same `CDR_UUID`. Only the leg that was answered may write trunk RTP stats, or the failed leg's empty stats could overwrite the good ones with NULL. Pinned in Task 5 (`leg_events` skips legs whose `variable_answer_epoch` is `0` or missing).
5. **RTP quality columns not silently zero**: a leg with no stats must store `NULL`, not `0` (`rtp_qos.py` NULL-vs-0 rule). A FreeSWITCH variable that is absent must become `None`. Pinned in Task 4.

Known semantic change, not a bug: `rtp_*_rx_mes` will hold FreeSWITCH's `rtp_audio_in_quality_percentage` (0–100), not Asterisk's MES. Same scale, different formula; Call Quality report thresholds get re-checked after cutover (Plan 3).

---

### Task 1: FreeSWITCH container, Sofia profiles, dialplan stubs, SIPp test rig

**Files:**
- Create: `docker/freeswitch/Dockerfile`
- Create: `docker/freeswitch/conf/vars.xml`, `docker/freeswitch/conf/freeswitch.xml`
- Create: `docker/freeswitch/conf/autoload_configs/{modules,event_socket,xml_curl,switch,sofia,acl,logfile}.conf.xml`
- Create: `docker/freeswitch/conf/sip_profiles/internal.xml`, `docker/freeswitch/conf/sip_profiles/external.xml`, `docker/freeswitch/conf/sip_profiles/external/.gitkeep`
- Create: `docker/freeswitch/conf/dialplan/from-internal.xml`, `docker/freeswitch/conf/dialplan/from-trunk.xml`
- Create: `docker/freeswitch/sounds/ss-noservice.wav`, `docker/freeswitch/sounds/an-error-has-occurred.wav` (8 kHz mono, copied from the Asterisk core sounds already in the asterisk image)
- Create: `docker/sipp/Dockerfile`, `docker/sipp/uac_register.xml`, `docker/sipp/uac_call.xml`, `docker/sipp/uas_answer.xml`, `docker/sipp/uas_busy.xml`, `docker/sipp/uas_noanswer.xml`
- Modify: `compose.yaml` (add `freeswitch` and `sipp-carrier` services; `asterisk` moves behind `profiles: [asterisk]` so it no longer starts by default)
- Modify: `.env.example` (`FREESWITCH_ESL_PASSWORD`, `FREESWITCH_DOMAIN`, `FREESWITCH_XML_SECRET`, `RECORDING_PATH`)

**Interfaces:**
- Produces: a running `freeswitch` service; ESL on `freeswitch:8021`; Sofia profiles `internal` and `external`; dialplan contexts `from-internal` and `from-trunk` that run `set rswitch_script=route_outbound|route_inbound` then `socket ${engine_esl}` with `engine_esl=$${engine_esl_addr} async full`; gateway include dir `/etc/freeswitch/sip_profiles/external/` (bind-mounted to `storage/freeswitch/gateways` so Laravel can write it); `mod_xml_curl` bound to `directory|configuration` at `http://python-api:8000/freeswitch/xml`.

- [ ] **Step 1: Write the Dockerfile.** Debian bookworm, build `sofia-sip` v1.13.17, `spandsp` (pin the commit with `git ls-remote https://github.com/freeswitch/spandsp HEAD` at build-authoring time and write it into `ARG SPANDSP_REF`), FreeSWITCH v1.10.12, and `mod_bcg729` (github.com/xadhoom/mod_bcg729, pinned the same way). Modules: `mod_sofia mod_event_socket mod_xml_curl mod_dptools mod_commands mod_dialplan_xml mod_sndfile mod_native_file mod_tone_stream mod_g723_1 mod_bcg729 mod_logfile mod_console mod_loopback`.

- [ ] **Step 2: Write the profiles.** `internal.xml`: `sip-ip=$${internal_sip_ip}`, `rtp-ip=$${internal_sip_ip}`, `sip-port=$${internal_sip_port}`, `context=from-internal`, `auth-calls=true`, `force-register-domain=$${domain}`, `force-register-db-domain=$${domain}`, `challenge-realm=auto_from`, `inbound-codec-prefs=PCMU`, `NDLB-force-rport=true`, `aggressive-nat-detection=true`, `enable-timer=false` (session timers off, matching the RG fix), `rtp-timeout-sec=120`, `rtp-hold-timeout-sec=1800`. `external.xml`: `sip-ip/rtp-ip=$${external_sip_ip}`, `sip-port=$${external_sip_port}`, `context=from-trunk`, `auth-calls=false`, `apply-inbound-acl=trunks`, `inbound-codec-prefs=G729,PCMA,PCMU`, `enable-timer=false`, `rtp-timeout-sec=120`, `<X-PRE-PROCESS cmd="include" data="external/*.xml"/>` inside `<gateways>`. RTP port range 10000–40000 in `switch.conf.xml`.

- [ ] **Step 3: Write `xml_curl.conf.xml`** with one binding: `gateway-url=http://python-api:8000/freeswitch/xml`, `bindings=directory|configuration`, `gateway-credentials=freeswitch:$${xml_secret}`, `timeout=5`. Static `acl.conf.xml` contains only the `trunks` and `sip_ips` lists as empty `default="deny"` lists; it is the fallback when the engine is down.

- [ ] **Step 4: Write the SIPp rig.** `uac_register.xml` registers a user with digest auth. `uac_call.xml` sends INVITE with digest auth, plays 5 s of PCMU RTP (`play_pcap_audio` with the SIPp-bundled `g711u.pcap`), then BYE. `uas_answer.xml` answers after 2 s ringing and plays RTP until BYE. `uas_busy.xml` returns 486. `uas_noanswer.xml` sends 180 and never answers.

- [ ] **Step 5: Bring it up and verify.**
Run: `./vendor/bin/sail up -d freeswitch && docker compose exec freeswitch fs_cli -x 'sofia status'`
Expected: both `internal` and `external` profiles show `RUNNING (0)`.
Run: `docker compose exec freeswitch fs_cli -x 'show modules' | grep -c -E 'mod_bcg729|mod_xml_curl|mod_event_socket'`
Expected: `3`

- [ ] **Step 6: Commit**
```bash
git add docker/freeswitch docker/sipp compose.yaml .env.example
git commit -m "feat(freeswitch): add FreeSWITCH container, Sofia profiles and SIPp rig"
```

---

### Task 2: ESL connection and variable translation

**Files:**
- Create: `python-services/call_control/connection.py`
- Create: `python-services/call_control/esl_protocol.py`
- Create: `python-services/call_control/fs_vars.py`
- Modify: `python-services/shared/config.py` (add settings below)
- Test: `python-services/tests/test_esl_protocol.py`, `python-services/tests/test_fs_vars.py`

**Interfaces:**
- Produces in `connection.py`: `class CallConnection(Protocol)` with exactly the members handlers use today: `route_action: Optional[str]`; `get_script() -> str`; `get_channel() -> str`; `get_extension() -> str`; `get_caller_id() -> str`; `get_caller_id_name() -> str`; `get_unique_id() -> str`; `get_sip_username() -> Optional[str]`; `async get_variable(name: str) -> Optional[str]`; `async set_variable(name: str, value: str) -> None`; `async exec(application: str, *args: str) -> str`; `async verbose(message: str, level: int = 1) -> None`; `async answer() -> None`; `async hangup() -> None`. `AgiConnection` gains `get_sip_username()` (regex `PJSIP/([^-]+)` on the channel, moved from `outbound_handler.py:164`) so both classes satisfy it.
- Produces in `esl_protocol.py`: `class EslConnection` (satisfies `CallConnection`); `__init__(reader, writer)`; `async connect() -> None` (sends `connect`, stores the reply headers URL-decoded in `self.channel_vars`, then sends `myevents`, `linger`, `event plain CHANNEL_EXECUTE_COMPLETE CHANNEL_HANGUP_COMPLETE`); `async execute(app: str, arg: str = "") -> dict[str, str]` (`sendmsg` with `call-command: execute`, `Event-UUID: <uuid4>`; waits for the `CHANNEL_EXECUTE_COMPLETE` whose `Application-UUID` matches; merges its `variable_*` headers into `channel_vars`; returns the event); `async wait_for_hangup(timeout: float = 14400) -> dict[str, str]` (returns `CHANNEL_HANGUP_COMPLETE`, merging its variables); `local_vars: dict[str, str]`; `close() -> None`.
- `set_variable` writes **only** to `local_vars` (and tracks `ROUTE_ACTION` into `route_action`). No round-trip: the flow runner pushes what FreeSWITCH needs. `get_variable` = `fs_vars.translate(name, self.channel_vars, self.local_vars)`. `exec("Playback", f)` → `execute("playback", sound_path(f))`; `exec("Wait", s)` → `execute("sleep", ms)`. `verbose` → `logger.info` (no round-trip). `get_script()` = `channel_vars["variable_rswitch_script"]`. `get_extension()` = `Caller-Destination-Number`. `get_caller_id()` = `Caller-Caller-ID-Number`. `get_unique_id()` = `Unique-ID`. `get_channel()` = `Channel-Name`. `get_sip_username()` = `variable_sip_auth_username`, else the user part of `variable_sip_acl_token`, else `None`.
- Produces in `fs_vars.py`: `translate(name: str, channel_vars: dict[str, str], local_vars: dict[str, str]) -> Optional[str]`; `dial_status(disposition: str) -> str`; `q850(cause_name: str) -> str`; `class VarsConnection` (read-only `CallConnection` over a plain event dict, used for trunk-leg events and tests).
- Settings added to `Settings`: `fs_esl_host: str = "freeswitch"`, `fs_esl_port: int = 8021`, `fs_esl_password: str = "ClueCon"`, `fs_domain: str = "rswitch.local"`, `fs_xml_secret: str = ""`, `engine_esl_port: int = 8084`, `recording_path: str = "/var/spool/rswitch/recording"`, `sounds_path: str = "/usr/share/freeswitch/sounds/rswitch"`.

`translate` lookup order: `local_vars[name]` first (anything the engine set wins), then this table, then `channel_vars["variable_" + name]`:

| Asterisk name the handlers read | FreeSWITCH source |
|---|---|
| `CALLERID(num)` | `Caller-Caller-ID-Number` |
| `CHANNEL(uniqueid)` | `Unique-ID` |
| `CHANNEL(pjsip,remote_addr)` | `variable_sip_network_ip` + `:` + `variable_sip_network_port` |
| `PJSIP_HEADER(read,User-Agent)` | `variable_sip_user_agent` |
| `HANGUPCAUSE` | `q850(variable_last_bridge_hangup_cause or variable_hangup_cause)` |
| `DIALSTATUS`, `ANSWEREDTIME`, `DIALEDTIME` | set into `local_vars` by the flow runner (Task 5) |
| `CALL_BILLSEC` | `str(int(variable_billmsec) // 1000)` |
| `CALL_DURATION` | `variable_duration` |
| `RTP_CUST_ALL`, `RTP_TRUNK_ALL` | `rtp_qos.summary_from_freeswitch(channel_vars)` (Task 4) |

- [ ] **Step 1: Write the failing tests** in `test_fs_vars.py`:
```python
@pytest.mark.parametrize("fs_disposition,expected", [
    ("SUCCESS", "ANSWER"), ("ORIGINATOR_CANCEL", "CANCEL"),
    ("NO_ANSWER", "NOANSWER"), ("NO_USER_RESPONSE", "NOANSWER"),
    ("USER_BUSY", "BUSY"), ("NORMAL_CIRCUIT_CONGESTION", "CONGESTION"),
    ("SWITCH_CONGESTION", "CONGESTION"), ("CALL_REJECTED", "CHANUNAVAIL"),
    ("NORMAL_UNSPECIFIED", "CHANUNAVAIL"), ("", "CHANUNAVAIL"),
])
def test_dial_status(fs_disposition, expected):
    assert dial_status(fs_disposition) == expected

@pytest.mark.parametrize("name,code", [
    ("NORMAL_CLEARING", "16"), ("USER_BUSY", "17"), ("NO_USER_RESPONSE", "18"),
    ("NO_ANSWER", "19"), ("SUBSCRIBER_ABSENT", "20"), ("CALL_REJECTED", "21"),
    ("NORMAL_UNSPECIFIED", "31"), ("NORMAL_CIRCUIT_CONGESTION", "34"),
    ("ORIGINATOR_CANCEL", "127"), ("UNALLOCATED_NUMBER", "1"), ("", ""),
])
def test_q850(name, code):
    assert q850(name) == code

def test_local_var_wins_over_channel():
    assert translate("CDR_UUID", {"variable_CDR_UUID": "a"}, {"CDR_UUID": "b"}) == "b"

def test_remote_addr_has_port():
    v = {"variable_sip_network_ip": "1.2.3.4", "variable_sip_network_port": "5062"}
    assert translate("CHANNEL(pjsip,remote_addr)", v, {}) == "1.2.3.4:5062"

def test_billsec_truncates_like_asterisk():
    assert translate("CALL_BILLSEC", {"variable_billmsec": "61999"}, {}) == "61"

def test_unknown_is_none():
    assert translate("NOPE", {}, {}) is None
```
`ORIGINATOR_CANCEL → "127"` is deliberate: RG history stores caller-cancel as cause 127 (44,760 rows), and reports depend on it.

- [ ] **Step 2: Write the failing tests** in `test_esl_protocol.py`, driving `EslConnection` with an `asyncio.StreamReader` fed canned ESL bytes and a fake writer that records writes: `test_connect_parses_channel_data` (URL-encoded `Caller-Destination-Number: 8801711%2B` decodes to `8801711+`; `get_script()` returns `route_outbound`); `test_connect_subscribes_events` (writes contain `myevents`, `linger`, `event plain CHANNEL_EXECUTE_COMPLETE CHANNEL_HANGUP_COMPLETE`); `test_execute_waits_for_matching_application_uuid` (a complete event for a different UUID arrives first and is ignored); `test_execute_merges_variables` (`variable_originate_disposition` from the complete event is readable afterwards); `test_set_variable_is_local_and_tracks_route_action` (no bytes written; `route_action == "REJECT"`); `test_get_sip_username_digest_then_acl` (`sip_auth_username` wins; falls back to `bob` from `sip_acl_token=bob@rswitch.local`); `test_wait_for_hangup_returns_event`.

- [ ] **Step 3: Run tests to verify they fail**
Run: `cd python-services && venv/bin/pytest tests/test_fs_vars.py tests/test_esl_protocol.py -v`
Expected: FAIL (`ModuleNotFoundError: call_control.fs_vars`)

- [ ] **Step 4: Implement** `connection.py`, `fs_vars.py`, `esl_protocol.py`, the settings, and `AgiConnection.get_sip_username()`. ESL framing: read headers to a blank line; if `Content-Length` is present read that many bytes as the body; events arrive as `Content-Type: text/event-plain` whose body is itself `Header: value` lines (URL-decode values with `urllib.parse.unquote`).

- [ ] **Step 5: Run tests to verify they pass**
Run: `cd python-services && venv/bin/pytest tests/test_fs_vars.py tests/test_esl_protocol.py -v`
Expected: PASS

- [ ] **Step 6: Commit**
```bash
git add python-services/call_control/{connection,esl_protocol,fs_vars,agi_protocol}.py python-services/shared/config.py python-services/tests/test_fs_vars.py python-services/tests/test_esl_protocol.py
git commit -m "feat(engine): add ESL connection with Asterisk-compatible variable translation"
```

---

### Task 3: Dial strings and caller identity

**Files:**
- Create: `python-services/call_control/dialstring.py`
- Create: `python-services/call_control/fs_identity.py`
- Modify: `python-services/call_control/outbound_handler.py:151-170` (username via `agi.get_sip_username()`; add the `both`-auth IP check), `:522`, `:727`, `:743`
- Modify: `python-services/call_control/inbound_handler.py:123`, `:249`, `:269`, `:277`, `:405`, `:440`
- Modify: `python-services/call_control/transit_handler.py:97`, `:111`
- Modify: `python-services/call_control/forward_handler.py:86` (trunk-id parse)
- Modify: every test in `tests/test_broadcast_billing.py`, `tests/test_call_direction.py`, `tests/test_get_call_legs.py` that builds a `PJSIP/...` dial string as handler input (channel names used by the AMI listener tests stay as they are until Plan 2)
- Test: `python-services/tests/test_dialstring.py`, `python-services/tests/test_fs_identity.py`

**Interfaces:**
- Produces in `dialstring.py`: `sip_user(username: str) -> str` → `user/{username}@{fs_domain}`; `trunk(number: str, endpoint: str) -> str` → `sofia/gateway/{endpoint}/{number}`; `ring_all(usernames: list[str]) -> str` → `sip_user(...)` joined with `,`; `trunk_id(dial_string: str) -> Optional[int]` → the `{id}` in `sofia/gateway/trunk-{direction}-{id}/...`, else `None`.
- Produces in `fs_identity.py`: `trunk_endpoint_for_ip(session, ip: str) -> Optional[str]` → `trunk-{direction}-{id}` of the active trunk whose `host` equals `ip` or whose comma-separated `incoming_ip_acl` contains it; lowest `id` wins on a tie; `None` if no match.
- Every `f"PJSIP/{x}"` becomes `sip_user(x)`; every `f"PJSIP/{n}@{ep}"` becomes `trunk(n, ep)`; the `&`-joined ring group becomes `ring_all(...)`.
- `both`-auth rule (Asterisk enforced it via `identify_by=ip`; FreeSWITCH does not): when the SIP account's `auth_type == "both"` and the source IP (from `CHANNEL(pjsip,remote_addr)`) is not in its comma-separated `allowed_ips`, call the existing `self._reject(...)` with reason `IP_NOT_ALLOWED`.

- [ ] **Step 1: Write the failing tests.** `test_dialstring.py`: `sip_user("1001") == "user/1001@rswitch.local"`; `trunk("8801711000000", "trunk-both-4") == "sofia/gateway/trunk-both-4/8801711000000"`; `ring_all(["a","b"]) == "user/a@rswitch.local,user/b@rswitch.local"`; `trunk_id("sofia/gateway/trunk-both-4/880171") == 4`; `trunk_id("user/1001@rswitch.local") is None`. `test_fs_identity.py` with a stub session returning rows: host match; `incoming_ip_acl="1.1.1.1, 2.2.2.2"` matches `2.2.2.2`; no match → `None`; disabled trunk ignored.

- [ ] **Step 2: Run tests to verify they fail**
Run: `cd python-services && venv/bin/pytest tests/test_dialstring.py tests/test_fs_identity.py -v`
Expected: FAIL (module not found)

- [ ] **Step 3: Implement both modules, then replace the dial-string sites and the username extraction listed above.**

- [ ] **Step 4: Verify no Asterisk dial strings remain in handlers**
Run: `grep -n 'PJSIP/' python-services/call_control/*_handler.py`
Expected: no output

- [ ] **Step 5: Run the whole suite**
Run: `cd python-services && venv/bin/pytest -v`
Expected: all pass (102 existing plus the new ones)

- [ ] **Step 6: Commit**
```bash
git add python-services/call_control python-services/tests
git commit -m "feat(engine): build FreeSWITCH dial strings and identify trunks by source IP"
```

---

### Task 4: RTP quality from FreeSWITCH variables

**Files:**
- Modify: `python-services/call_control/rtp_qos.py` (add `summary_from_freeswitch`; module docstring gains a FreeSWITCH section)
- Create: `python-services/tests/fixtures/fs_hangup_a_leg.txt`, `python-services/tests/fixtures/fs_hangup_trunk_leg.txt`
- Test: `python-services/tests/test_rtp_qos.py` (extend)

**Interfaces:**
- Consumes: Task 1's running container and SIPp rig.
- Produces: `summary_from_freeswitch(channel_vars: dict[str, str]) -> str`, returning the same `key=value;` format `_parse_summary` already reads, so `read_rtp_qos()`, `call_end_handler.py` and `leg_qos_handler.py` do not change. Keys emitted only when the source variable exists and is non-empty: `rxcount←variable_rtp_audio_in_media_packet_count`, `txcount←variable_rtp_audio_out_media_packet_count`, `lp←variable_rtp_audio_in_skip_packet_count`, `rxjitter←variable_rtp_audio_in_jitter_max_variance` divided by 1000 when the fixture shows milliseconds, `rxmes←variable_rtp_audio_in_quality_percentage`. `rlp` and `rtt` are emitted only if the fixture shows FreeSWITCH variables for remote loss and round-trip time; otherwise they stay absent (→ `NULL`).

- [ ] **Step 1: Capture real fixtures.** With Task 1's stack up, register SIPp as a test user and place a 5 s call to `sipp-carrier` (`uas_answer.xml`) through a hand-written gateway. Capture both legs' events: `docker compose exec freeswitch fs_cli -x '/event plain CHANNEL_HANGUP_COMPLETE'`. Save the A leg to `fs_hangup_a_leg.txt` and the trunk leg to `fs_hangup_trunk_leg.txt`. Confirm the variable names above exist in the capture. If one is named differently, use the captured name and note it in the docstring.

- [ ] **Step 2: Write the failing tests.** `test_fs_summary_from_fixture_parses`: load the A-leg fixture, run `_parse_summary(summary_from_freeswitch(vars))`, assert `rxcount` is between 200 and 300 (5 s at 50 pps) and `rxmes` is present. `test_fs_absent_stats_stay_null`: `read_rtp_qos(VarsConnection({}), "CUST")` returns all `None`. `test_fs_zero_packets_is_zero_not_null`: `variable_rtp_audio_in_media_packet_count="0"` gives `rx_count == 0`. `test_fs_nan_jitter_is_none`: jitter `"nan"` gives `rx_jitter is None`.

- [ ] **Step 3: Run tests to verify they fail**
Run: `cd python-services && venv/bin/pytest tests/test_rtp_qos.py -v -k fs_`
Expected: FAIL (`summary_from_freeswitch` not defined)

- [ ] **Step 4: Implement `summary_from_freeswitch`**, and wire `fs_vars.translate` so `RTP_CUST_ALL` and `RTP_TRUNK_ALL` both return `summary_from_freeswitch(channel_vars)` (each leg's own event carries its own stats).

- [ ] **Step 5: Run tests to verify they pass**
Run: `cd python-services && venv/bin/pytest tests/test_rtp_qos.py -v`
Expected: PASS (existing Asterisk tests included)

- [ ] **Step 6: Commit**
```bash
git add python-services/call_control/rtp_qos.py python-services/call_control/fs_vars.py python-services/tests
git commit -m "feat(engine): read per-leg RTP quality from FreeSWITCH hangup variables"
```

---

### Task 5: Call flow runner, ESL server and trunk-leg listener

**Files:**
- Create: `python-services/call_control/flows.py`
- Create: `python-services/call_control/esl_server.py`
- Create: `python-services/call_control/leg_events.py`
- Modify: `python-services/main.py:91-93` (start `start_esl_server` and `run_leg_event_listener` instead of `start_agi_server`)
- Test: `python-services/tests/test_flows.py`, `python-services/tests/test_leg_events.py`

**Interfaces:**
- Consumes: `EslConnection` and `VarsConnection` (Task 2), `dialstring` (Task 3), the existing handler classes unchanged.
- Produces in `flows.py`: `async run_outbound(conn, session) -> None` (mirrors `[from-internal]`); `async run_inbound(conn, session) -> None` (mirrors `[from-trunk]`); `async dial(conn, dial_string: str, timeout: int, *, trunk_leg: bool) -> str` (returns DIALSTATUS); `async finish(conn, session) -> None` (waits for hangup, then runs `CallEndHandler().handle(conn, session)` only when `CDR_UUID` is set, matching `[hangup-handler]`).
- Produces in `esl_server.py`: `async start_esl_server(host: str = "127.0.0.1", port: int = 8084) -> None`, which dispatches on `conn.get_script()` (`route_outbound` → `run_outbound`, `route_inbound` → `run_inbound`), wrapped in the existing `agi_request_timer(script)` so Prometheus labels stay unchanged.
- Produces in `leg_events.py`: `async run_leg_event_listener() -> None`: an inbound ESL connection to `fs_esl_host:fs_esl_port`, `auth {password}`, filtered to `CHANNEL_HANGUP_COMPLETE` with `variable_rswitch_leg=trunk`; events whose `variable_answer_epoch` is `0` or missing are skipped (the leg never answered, so it carried no audio. This is stricter than Asterisk, which ran `[leg-qos]` on every dialled trunk leg and relied on the failed leg hanging up first); each remaining event goes to `LegQosHandler().handle(VarsConnection(event), session)`. Reconnects every 5 s on failure.

The flow runner reproduces `extensions.conf` exactly:

| `extensions.conf` | FreeSWITCH via `conn.execute` |
|---|---|
| handler error / `AGISTATUS != SUCCESS` | `answer`; `playback {sounds}/an-error-has-occurred.wav`; `hangup` |
| `ROUTE_ACTION=REJECT` | `answer`; `sleep 500`; `playback {sounds}/ss-noservice.wav`; `hangup` |
| `Set(CALLERID(name/num)=ROUTE_CLI_*)` | applied to the B leg as `origination_caller_id_name/number` in the dial string's `{...}` block (outbound and internal only) |
| `MixMonitor(... ,b)` when `RECORD_CALL=1` | `set RECORD_BRIDGE_REQ=true`; `record_session {recording_path}/{CDR_UUID}.wav` |
| `Set(__CDR_UUID=...)` | `CDR_UUID=<uuid>` in the dial string's `{...}` block |
| `Dial(..., T, gTb(set-jb^s^1))` | `bridge {CDR_UUID=..,rswitch_leg=trunk,jitterbuffer_msec=60:200,call_timeout=T,ignore_early_media=false}<dial string>`; for `ring_all` the per-leg vars go in `[...]` before each target |
| `Set(JITTERBUFFER(adaptive)=default)` (inbound) | `jitterbuffer 60:200` on the A leg before the bridge |
| failover on DIALSTATUS ≠ ANSWER with `ROUTE_FAILOVER` set | a second `dial(...)` with `ROUTE_FAILOVER` |
| CFNR/CFB on `FORWARD_ENABLED=1` (`cfnr`+NOANSWER, `cfb`+BUSY, `cfnr_cfb`+either) | `ForwardCallHandler().handle(conn, session)`; if `FORWARD_CDR_UUID` is set, copy it into `CDR_UUID`; `dial(FORWARD_DIAL_STRING, 60, trunk_leg=is_trunk)` |
| `DIALSTATUS`, `ANSWEREDTIME`, `DIALEDTIME` | `dial()` writes into `local_vars`: `DIALSTATUS=dial_status(variable_originate_disposition)`; `DIALEDTIME` = whole seconds from just before the `bridge` was sent to hangup (measured with `time.monotonic()` in the engine); `ANSWEREDTIME = str(int(variable_billmsec) // 1000)` when DIALSTATUS is ANSWER, else `""` |

- [ ] **Step 1: Write the failing tests** in `test_flows.py`, using a `FakeConn` (implements `CallConnection` plus `execute`/`wait_for_hangup`, records `(app, arg)` tuples, returns scripted `originate_disposition`s) and handlers monkeypatched to set chosen variables:
  - `test_reject_plays_noservice`: `ROUTE_ACTION=REJECT` → executes exactly `answer`, `sleep 500`, `playback …/ss-noservice.wav`, `hangup`.
  - `test_handler_exception_plays_error_and_hangs_up`: handler raises → `answer`, `playback …/an-error-has-occurred.wav`, `hangup`; no `bridge`.
  - `test_outbound_bridge_carries_cdr_uuid_and_cli`: bridge arg contains `CDR_UUID=u1`, `rswitch_leg=trunk`, `origination_caller_id_number=8809610`, `call_timeout=60`, and ends with `sofia/gateway/trunk-both-4/880171`.
  - `test_outbound_failover_on_busy`: first bridge `USER_BUSY`, `ROUTE_FAILOVER` set → a second bridge to the failover string; `DIALSTATUS` ends as the second result.
  - `test_outbound_no_failover_when_answered`: one bridge only.
  - `test_record_call_starts_record_session`: `RECORD_CALL=1` → `set RECORD_BRIDGE_REQ=true` then `record_session /var/spool/rswitch/recording/u1.wav` before `bridge`.
  - `test_inbound_cfnr_forwards_on_noanswer` and `test_inbound_cfb_does_not_forward_on_noanswer`.
  - `test_dialedtime_excludes_routing_time`: handler sleeps 0.2 s before returning; `DIALEDTIME` equals only the bridge-to-hangup span the fake reports.
  - `test_finish_skips_call_end_without_cdr_uuid` and `test_finish_runs_call_end_with_cdr_uuid`.

  In `test_leg_events.py`: `test_trunk_leg_event_updates_cdr` (an event with `variable_CDR_UUID=u1` and `variable_rswitch_leg=trunk` calls `LegQosHandler.handle` once, and `get_variable("CDR_UUID") == "u1"`); `test_non_trunk_leg_ignored`; `test_unanswered_failover_leg_ignored` (`variable_answer_epoch=0` → handler not called).

- [ ] **Step 2: Run tests to verify they fail**
Run: `cd python-services && venv/bin/pytest tests/test_flows.py tests/test_leg_events.py -v`
Expected: FAIL (module not found)

- [ ] **Step 3: Implement `flows.py`, `esl_server.py`, `leg_events.py`, and switch `main.py` over.** `agi_server.py` stays in the tree, unused, until Plan 3 deletes Asterisk.

- [ ] **Step 4: Run the whole suite**
Run: `cd python-services && venv/bin/pytest -v`
Expected: PASS

- [ ] **Step 5: Commit**
```bash
git add python-services/call_control python-services/main.py python-services/tests
git commit -m "feat(engine): run call flows over ESL and capture trunk-leg QoS from events"
```

---

### Task 6: SIP directory and ACLs served to FreeSWITCH

**Files:**
- Create: `python-services/call_control/fs_xml.py`
- Modify: `python-services/main.py` (mount `POST /freeswitch/xml`)
- Test: `python-services/tests/test_fs_xml.py`

**Interfaces:**
- Produces: `render_user(row: dict, domain: str) -> str`, `render_acl(trunk_ips: list[str], sip_ip_users: list[tuple[str, str]]) -> str`, `NOT_FOUND: str` (`<document type="freeswitch/xml"><section name="result"><result status="not found"/></section></document>`), and the route `POST /freeswitch/xml`. The route requires HTTP Basic `freeswitch:{fs_xml_secret}` and returns 401 otherwise. It dispatches on form fields: `section=directory` with `user` set → one active SIP account by `username` → `render_user`; `section=directory` with `purpose=network-list` → every active `ip`-auth account with its IPs as `cidr` params; `section=configuration&key_value=acl.conf` → `render_acl`; anything else → `NOT_FOUND`, which makes FreeSWITCH fall back to its static file.
- `render_user` emits: `<user id="{username}" cacheable="300000">`; params `password` (only for `password`/`both`) and `cidr` (`{ip}/32` per IP, only for `ip`); variables `user_context=from-internal`, `rswitch_sip_id={id}`, `effective_caller_id_name`, `effective_caller_id_number`, `absolute_codec_string=PCMU`.
- `render_acl` emits list `trunks` (`default="deny"`, one `allow cidr="{ip}/32"` per active trunk host and `incoming_ip_acl` entry) and list `sip_ips` (`default="deny"`, `<node type="allow" domain="{fs_domain}"/>`).

- [ ] **Step 1: Write the failing tests:** `test_password_user_has_password_and_context`; `test_ip_user_has_cidr_no_password`; `test_both_user_has_password_no_cidr` (the IP half is enforced in the handler, Task 3); `test_caller_id_escaped` (`caller_id_name='A&B "x"'` is XML-escaped); `test_acl_lists_trunk_host_and_extra_ips` (host `10.246.31.4` plus `incoming_ip_acl="1.1.1.1, 2.2.2.2"` gives three `/32` nodes); `test_route_rejects_bad_secret` (FastAPI `TestClient` gets 401); `test_unknown_section_not_found`.

- [ ] **Step 2: Run tests to verify they fail**
Run: `cd python-services && venv/bin/pytest tests/test_fs_xml.py -v`
Expected: FAIL

- [ ] **Step 3: Implement `fs_xml.py` and mount the route.**

- [ ] **Step 4: Run tests to verify they pass**
Run: `cd python-services && venv/bin/pytest tests/test_fs_xml.py -v`
Expected: PASS

- [ ] **Step 5: Verify against the live container.** Insert a test SIP account, then:
Run: `docker compose exec freeswitch fs_cli -x 'xml_locate directory domain name rswitch.local'` after triggering a REGISTER with `docker/sipp/uac_register.xml`
Expected: SIPp reports `200 OK` for REGISTER; `fs_cli -x 'sofia status profile internal reg'` lists the user.

- [ ] **Step 6: Commit**
```bash
git add python-services/call_control/fs_xml.py python-services/main.py python-services/tests/test_fs_xml.py
git commit -m "feat(engine): serve SIP directory and trunk ACLs to FreeSWITCH via xml_curl"
```

---

### Task 7: Laravel provisioning talks to FreeSWITCH

**Files:**
- Create: `config/freeswitch.php` (`esl_host`, `esl_port`, `esl_password`, `domain`, `gateway_dir`, all from env; `gateway_dir` defaults to `storage_path('freeswitch/gateways')`)
- Create: `app/Services/FreeSwitch/EslClient.php`
- Create: `database/migrations/2026_11_08_000001_add_from_domain_to_trunks.php` (`trunks.from_domain` varchar(255) nullable, after `port`)
- Modify: `app/Services/SipProvisioningService.php` (no `ps_*` writes)
- Modify: `app/Services/TrunkProvisioningService.php` (gateway XML instead of `ps_*`)
- Modify: `app/Models/Trunk.php` (`from_domain` fillable) and the admin trunk form plus validation in `app/Http/Controllers/Admin/TrunkController.php`
- Modify: the `ps_*` / `reloadPjsip` call sites: `app/Console/Commands/ImportWeblink.php`, `ImportWeblinkDelta.php`, `ProvisionCyberNestClients.php`, `app/Http/Controllers/{Admin,Client,Reseller}/SipAccountController.php`, `app/Observers/UserObserver.php`
- Modify: `config/filesystems.php:52` (default `RECORDING_PATH` becomes `/var/spool/rswitch/recording`)
- Test: `tests/Feature/FreeSwitch/SipProvisioningServiceTest.php`, `tests/Feature/FreeSwitch/TrunkProvisioningServiceTest.php`

**Interfaces:**
- Produces: `EslClient::__construct(string $host, int $port, string $password)`, `EslClient::api(string $command): string` (inbound ESL: `auth`, `api <cmd>`, read `Content-Length` body; throws `RuntimeException` on auth failure or a 3 s timeout). Bound as a singleton in `AppServiceProvider` from `config('freeswitch.*')` so tests can swap in a fake.
- `SipProvisioningService` keeps its public signatures: `provision(SipAccount $sip, bool $skipReload = false): void` → `api("xml_flush_cache id {$username} {$domain}")`, and when `skipReload` is false and the account is `ip`/`both`, `api("reloadacl")`. `deprovision(SipAccount $sip, bool $skipReload = false): void` → flush cache plus `api("sofia profile internal flush_inbound_reg {$username}@{$domain} reboot")`. `reloadPjsip()` is renamed `reloadSwitch(): void` → `api("reloadacl")`; update every caller. ESL failures are logged and swallowed, as AMI failures are today: a FreeSWITCH that is down must not block saving a SIP account.
- `TrunkProvisioningService` keeps `provisionAll()`, `provision(Trunk)`, `deprovision(Trunk)`, `trunkId(Trunk)`. For `outgoing`/`both` trunks, `provision` writes `{gateway_dir}/{trunkId}.xml`: `<include><gateway name="{trunkId}">` with params `proxy={host}:{port}`, `register=false` (or `true` plus `username`/`password` when `register=1`), `username`/`password` when set, `from-domain={from_domain}` when set, `caller-id-in-from=true`, `ping=0` (matches `qualify_frequency=0` today), `codec-prefs` from `codec_allow` mapped `ulaw→PCMU, alaw→PCMA, g729→G729`. Then it runs `api("sofia profile external killgw {trunkId}")`, `api("sofia profile external rescan")`, `api("reloadacl")`. `deprovision` deletes the file, runs `killgw`, then `reloadacl`. Writes are atomic (temp file + `rename`).

- [ ] **Step 1: Write the failing tests** with a `FakeEslClient` that records commands:
  - `test_provision_password_account_flushes_cache`: commands are exactly `["xml_flush_cache id 1001 rswitch.local"]`, and `DB::table('ps_endpoints')->count()` is unchanged.
  - `test_provision_skip_reload_does_not_reloadacl` for an `ip` account.
  - `test_deprovision_kicks_registration`.
  - `test_esl_down_does_not_throw`: the fake throws `RuntimeException`; `provision()` returns normally and logs a warning.
  - `test_trunk_gateway_xml`: trunk `both`, host `10.246.31.4`, `from_domain=10.246.31.4`, `codec_allow=g729,alaw,ulaw` → the file `trunk-both-4.xml` contains `name="trunk-both-4"`, `proxy` value `10.246.31.4:5060`, `from-domain` value `10.246.31.4`, `codec-prefs` value `G729,PCMA,PCMU`, `register` value `false`; commands end with `killgw trunk-both-4`, `rescan`, `reloadacl`.
  - `test_incoming_only_trunk_writes_no_gateway_but_reloads_acl`.
  - `test_deprovision_removes_gateway_file`.

- [ ] **Step 2: Run tests to verify they fail**
Run: `/opt/homebrew/bin/php vendor/bin/phpunit tests/Feature/FreeSwitch`
Expected: FAIL

- [ ] **Step 3: Implement** the config, client, migration, both services, the trunk form field, and the call-site updates.

- [ ] **Step 4: Verify no Asterisk realtime writes remain**
Run: `grep -rnE "ps_(endpoints|auths|aors|contacts|endpoint_id_ips)|reloadPjsip" app --include=*.php`
Expected: no output. Plan 2 owns the read-only `ps_contacts` uses in `OperationalReportController.php` and `TrunkHealthCheck.php`; if they appear here, leave them and list them in the commit message.

- [ ] **Step 5: Run tests to verify they pass**
Run: `/opt/homebrew/bin/php vendor/bin/phpunit tests/Feature/FreeSwitch && /opt/homebrew/bin/php vendor/bin/phpunit`
Expected: PASS, full suite green

- [ ] **Step 6: Commit**
```bash
git add app config database tests/Feature/FreeSwitch resources
git commit -m "feat(provisioning): provision SIP accounts and trunks to FreeSWITCH"
```

---

### Task 8: End-to-end calls in Docker

**Files:**
- Create: `docker/sipp/run-e2e.sh`
- Create: `docs/freeswitch/e2e-results.md` (the run's output, committed as evidence)

**Interfaces:**
- Consumes: everything above. Seeds through Laravel (`artisan tinker --execute`) so provisioning runs for real: one reseller and one client with balance and rates for `880`, SIP account `1001` (password auth), trunk `trunk-both-1` pointing at `sipp-carrier` with `from_domain` set, a DID `09610000001` routed to `1001`.

- [ ] **Step 1: Write `run-e2e.sh`.** Each scenario runs SIPp, waits 3 s for the CDR write, then asserts with `mysql -N -e` on the newest `call_records` row (always bounded by `call_start >= NOW() - INTERVAL 1 HOUR`). It prints `PASS`/`FAIL` per scenario and exits non-zero on any failure.
  1. Outbound answered: `1001` dials `8801711000000`, carrier answers, 5 s talk → `disposition='ANSWERED'`, `billsec BETWEEN 4 AND 6`, `duration >= billsec + 2` (the 2 s ring), `call_flow='sip_to_trunk'`, `rtp_cust_rx_count > 0`, `rtp_trunk_rx_count > 0`, `total_cost > 0` (the row reaches `status` `rated` or `charged` within 10 s).
  2. Outbound busy: carrier `uas_busy.xml` → `disposition='BUSY'`, `hangup_cause='17'`.
  3. Outbound no answer: carrier `uas_noanswer.xml`, route dial timeout 10 s → `disposition='NO ANSWER'`.
  4. Caller cancels while ringing → `disposition='CANCEL'`, `hangup_cause='127'`.
  5. Failover: two trunks on the route, primary returns 503, secondary answers → `disposition='ANSWERED'`, `outgoing_trunk_id` = the secondary.
  6. Inbound DID: carrier sends to `09610000001` on the external profile → `1001` (registered SIPp UAS) rings and answers → `disposition='ANSWERED'`, `call_flow='trunk_to_sip'`.
  7. Unknown source IP on the external profile → no CDR row and a SIP `403`.
  8. Reject: client balance 0 → caller gets 200 then BYE after the prompt (SIPp sees 200 + BYE) and the CDR has `disposition='FAILED'`.
  9. Recording: SIP account with `allow_recording=1` → `{RECORDING_PATH}/{uuid}.wav` exists and is larger than 40 KB.

- [ ] **Step 2: Run it**
Run: `./vendor/bin/sail up -d && docker/sipp/run-e2e.sh`
Expected: 9 × `PASS`, exit 0. Fix any failure in the task that owns that code, rerun, and do not continue until all nine pass.

- [ ] **Step 3: Run both unit suites once more**
Run: `cd python-services && venv/bin/pytest -q && cd .. && /opt/homebrew/bin/php vendor/bin/phpunit`
Expected: both green

- [ ] **Step 4: Commit**
```bash
git add docker/sipp/run-e2e.sh docs/freeswitch/e2e-results.md
git commit -m "test(freeswitch): end-to-end SIP call scenarios against FreeSWITCH"
```
