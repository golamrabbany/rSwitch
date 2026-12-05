# WebRTC Live Listening Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The super admin listens to a live call over WebRTC (UDP audio straight from FreeSWITCH to the browser), listen-only, audited, with the existing listening kept as a fallback.

**Architecture:** A new loopback-only sofia profile `webrtc` takes JsSIP calls arriving through nginx (`/listen-sip`, auth-checked by Laravel first). Its only dialplan eavesdrops the one call a one-time credential was minted for. Laravel asks the engine for that credential with the existing signed listen token; the engine keeps it in Redis for 60 s, serves it once to FreeSWITCH's directory lookup (webrtc profile only), and audits start/stop from channel events.

**Tech Stack:** FreeSWITCH 1.10.12 mod_sofia (WS + DTLS-SRTP), Python engine (FastAPI, redis-py, mod_xml_curl handler), Laravel 12, Alpine.js modal, JsSIP (CDN, pinned + SRI), SIPp + headless Chromium for the e2e test.

**Spec:** `docs/superpowers/specs/2026-12-05-webrtc-live-listen-design.md`

## Global Constraints

- Super admin only (`role: super_admin`), every entry point checks it.
- Listen-only: the `webrtc-listen` context contains no `bridge`, `transfer`, `execute_extension`, gateway or `sofia/` dial string; DTMF control of eavesdrop disabled.
- Credential: user `wl-` + 16 lowercase hex; password 32 random bytes (hex); Redis key `rswitch:webrtc_listen:<user>`; TTL **60 s**; single use (GETDEL).
- Credential served only when mod_xml_curl `sip_profile` == `webrtc`; the `webrtc` profile never serves a normal SIP account.
- Max **5** concurrent WebRTC listeners (dialplan `limit`).
- FreeSWITCH WebSocket binds loopback on RG (`127.0.0.1:5066`); never reachable from the internet except via nginx `/listen-sip` behind `auth_request`.
- Media IP = `$${internal_sip_ip}` (RG 123.136.31.91); RTP uses the existing global 10000–40000 range; no firewall change.
- Switch `webrtc_listen_enabled` (`SystemSetting`, boolean, default **false**).
- Audit actions: `call.listen.request` (Laravel, at minting), `call.listen.start` / `call.listen.stop` (engine, channel answer/hangup); all carry the `wl-` user.
- No change to `internal.xml`, `external.xml`, `from-internal.xml`, `from-trunk.xml`.
- No blocking I/O added to the engine's event loop paths beyond the existing pattern (directory handler); audit DB writes from `fs_monitor` go through `asyncio.to_thread`.
- Nothing on RG until Task 9, which needs the user's explicit go for the ~03:00 restart.

## Review Focus

1. A `wl-` credential presented on the **internal** profile (port 5060) must be refused — someone could try the customer profile. → test in Task 2 and Task 8.
2. A credential reused a second time, or after 60 s, must be refused. → Task 1 unit tests + Task 8 e2e.
3. The target call ends while listening: the listener's channel must end and `call.listen.stop` be written once. → Task 3 test.
4. A WebRTC listener must not appear in Active Calls or call counts. → Task 3 test.
5. The switch turned off must refuse new listens immediately (settings cache cleared on update). → Task 5 test.

## File Structure

| File | Responsibility |
|---|---|
| `python-services/monitoring/webrtc_listen.py` (new) | credential mint/take in Redis, audit param builders |
| `python-services/main.py` | `POST /api/webrtc-listen/credential` |
| `python-services/call_control/fs_xml.py` | directory gating for `wl-` users |
| `python-services/monitoring/fs_monitor.py` | skip `webrtc` channels; audit start/stop |
| `docker/freeswitch/conf/sip_profiles/webrtc.xml` (new) | the profile |
| `docker/freeswitch/conf/dialplan/webrtc-listen.xml` (new) | eavesdrop-only context |
| `docker/freeswitch/conf/vars.xml` | `webrtc_ws_ip` from env `FS_WEBRTC_WS_IP` (default `127.0.0.1`) |
| `compose.yaml` | `FS_WEBRTC_WS_IP: 0.0.0.0` for local tests only |
| `app/Http/Controllers/Admin/LiveListenController.php` | `webrtc()` endpoint |
| `app/Http/Controllers/ListenSipAuthController.php` (new) | nginx `auth_request` target |
| `database/migrations/2026_12_05_000001_add_webrtc_listen_setting.php` (new) | setting row |
| `routes/web.php` | two routes |
| `resources/views/admin/operational-reports/active-calls.blade.php` | WebRTC path in `listenModal()` |
| `installer/templates/nginx.conf.template` | `/listen-sip` + internal auth location |
| `docker/sipp/run-webrtc-listen.sh`, `docker/webrtc-test/` (new) | e2e with headless Chromium |

---

### Task 1: Engine credentials (mint, take, API endpoint)

**Files:** Create `python-services/monitoring/webrtc_listen.py`; Modify `python-services/main.py`; Test `python-services/tests/test_webrtc_listen.py`

**Interfaces:**
- Produces: `KEY_PREFIX = "rswitch:webrtc_listen:"`, `TTL_SECONDS = 60`;
  `mint_credential(r, admin_id: int, target_uuid: str, linked_id: str) -> dict` returning `{"user": "wl-<16hex>", "password": "<64hex>"}` and storing JSON `{password, target_uuid, admin_id, linked_id}` with `ex=60`;
  `take_credential(r, user: str) -> dict | None` (atomic `getdel`; `None` if missing, malformed, or user not matching `^wl-[0-9a-f]{16}$`).
- Endpoint `POST /api/webrtc-listen/credential` body `{"token": str}` → 401 if `verify_listen_token` fails; 404 `{"error":"call_ended"}` if `get_monitor().get_call_legs(claims["lid"])` has no caller leg; else 200 `{"user","password","domain": settings.fs_domain}`, minted with `target_uuid = caller_leg.unique_id`.

- [ ] **Step 1:** Write tests (fakeredis-style stub dict with `set(..., ex=)`/`getdel`):
  `test_mint_stores_with_60s_ttl` (stored ttl == 60, user matches `^wl-[0-9a-f]{16}$`, password 64 hex),
  `test_take_is_single_use` (first take returns dict with `target_uuid`, second returns None),
  `test_take_rejects_non_wl_user` (`take_credential(r, "7770001")` is None and does not touch Redis),
  `test_endpoint_rejects_bad_token` (401), `test_endpoint_call_ended` (404), `test_endpoint_mints_for_caller_leg` (200, stored target_uuid == caller leg uuid; uses FastAPI TestClient with monkeypatched monitor and redis).
- [ ] **Step 2:** `venv/bin/python -m pytest tests/test_webrtc_listen.py -v` → FAIL (module missing).
- [ ] **Step 3:** Implement the module (use `secrets.token_hex`) and the endpoint (redis via `shared.redis_client.get_redis()`).
- [ ] **Step 4:** Tests pass; full suite `venv/bin/python -m pytest -q` green.
- [ ] **Step 5:** Commit `feat(listen): one-time WebRTC listen credentials in the engine`.

### Task 2: Directory gating in `fs_xml.py`

**Files:** Modify `python-services/call_control/fs_xml.py`, `python-services/main.py` (pass redis); Test `python-services/tests/test_fs_xml.py`

**Interfaces:**
- Consumes: `take_credential` (Task 1).
- Produces: `handle_xml_request(form, auth_header, session, secret, domain, redis_client=None)`; for `section=directory`, `user` starting `wl-`: only if `form.get("sip_profile") == "webrtc"` and `take_credential` returns a record → `render_listen_user(user, record, domain)` = directory user with `<param name="password">` and `<variables>` `listen_target_uuid`, `listen_admin_id`, `listen_linked_id`, `listen_user`, `user_context=webrtc-listen`; else `NOT_FOUND`. Any non-`wl-` user requested with `sip_profile == "webrtc"` → `NOT_FOUND` without a DB query.

- [ ] **Step 1:** Tests: `test_wl_user_served_on_webrtc_profile` (XML contains password and `listen_target_uuid` value), `test_wl_user_refused_on_internal_profile` (NOT_FOUND and credential NOT consumed), `test_wl_user_single_use` (second request NOT_FOUND), `test_sip_account_refused_on_webrtc_profile` (NOT_FOUND, session.execute not called), `test_wl_password_is_xml_escaped` (escape helper used).
- [ ] **Step 2:** Run → FAIL. **Step 3:** Implement. **Step 4:** Pass + full suite. **Step 5:** Commit `feat(listen): serve WebRTC listen users only on the webrtc profile`.

### Task 3: `fs_monitor` — hide listener channels, audit start/stop

**Files:** Modify `python-services/monitoring/fs_monitor.py`, `python-services/monitoring/webrtc_listen.py`; Test `python-services/tests/test_fs_monitor_webrtc.py`

**Interfaces:**
- Produces in `webrtc_listen.py`: `build_audit_params(action: str, admin_id: int, data: dict) -> dict` (same column shape as `listen_audit.build_listen_stop_params`, `user_agent="rswitch-engine"`), `write_audit(action, admin_id, data) -> None` (best-effort sync insert).
- `fs_monitor`: a channel whose `_profile(Channel-Name) == "webrtc"` never enters `_legs`/`_rows`/stats. On its `CHANNEL_ANSWER`: `await asyncio.to_thread(write_audit, "call.listen.start", admin, {wl_user, target_uuid, linked_id})`; on `CHANNEL_HANGUP_COMPLETE`: `"call.listen.stop"` with `duration_seconds` from answer to hangup. Values from event fields `variable_listen_admin_id`, `variable_listen_target_uuid`, `variable_listen_linked_id`, `variable_listen_user`. Stop written once even if hangup repeats.

- [ ] **Step 1:** Tests: `test_webrtc_channel_not_in_active_calls` (create+answer a `sofia/webrtc/wl-...` channel → `get_stats()` unchanged, no row), `test_answer_writes_listen_start`, `test_hangup_writes_listen_stop_once_with_duration` (monkeypatch `write_audit`, assert args), `test_unanswered_listener_writes_no_start`.
- [ ] **Step 2–5:** FAIL → implement → pass + full suite → commit `feat(listen): audit WebRTC listens from channel events; hide listeners from Active Calls`.

### Task 4: FreeSWITCH profile + listen-only dialplan

**Files:** Create `docker/freeswitch/conf/sip_profiles/webrtc.xml`, `docker/freeswitch/conf/dialplan/webrtc-listen.xml`; Modify `docker/freeswitch/conf/vars.xml`, `compose.yaml`; Test `python-services/tests/test_webrtc_dialplan.py`

**Interfaces:**
- Profile `webrtc`: `sip-ip 127.0.0.1`, `sip-port 5070`, `ws-binding $${webrtc_ws_ip}:5066`, `rtp-ip`/`ext-rtp-ip $${internal_sip_ip}`, `context webrtc-listen`, `auth-calls true`, `inbound-codec-prefs PCMU,PCMA`, `apply-candidate-acl` / `rtp-timeout` etc. as needed for browser ICE (builder's call; proven by Task 8).
- Context `webrtc-listen`, one extension: condition `${listen_target_uuid}` matches `^[0-9a-f-]{36}$`; `limit hash webrtc_listen global 5 !USER_BUSY`; `set eavesdrop_enable_dtmf=false`; `answer`; `eavesdrop ${listen_target_uuid}`; `hangup`. Anti-action: `hangup CALL_REJECTED`.

- [ ] **Step 1:** Test (parse XML with `xml.etree`): `test_context_has_only_eavesdrop_path` (applications ⊆ {limit,set,answer,eavesdrop,hangup}; no `sofia/`, `gateway`, `bridge`, `transfer`), `test_profile_binds_loopback_by_default` (`webrtc_ws_ip` default in vars.xml is `127.0.0.1`), `test_profile_context_is_webrtc_listen`.
- [ ] **Step 2:** FAIL. **Step 3:** Write the XML; `compose.yaml` freeswitch env `FS_WEBRTC_WS_IP: 0.0.0.0` (local only).
- [ ] **Step 4:** Tests pass; locally `docker compose up -d freeswitch` then `docker compose exec freeswitch fs_cli -x 'sofia status'` shows `webrtc` RUNNING, and `fs_cli -x 'sofia status profile internal'` unchanged.
- [ ] **Step 5:** Commit `feat(listen): loopback-only webrtc profile with an eavesdrop-only dialplan`.

### Task 5: Laravel endpoints, setting, routes

**Files:** Modify `app/Http/Controllers/Admin/LiveListenController.php`, `routes/web.php`; Create `app/Http/Controllers/ListenSipAuthController.php`, migration `2026_12_05_000001_add_webrtc_listen_setting.php`; Test `tests/Feature/Admin/WebrtcListenTest.php`

**Interfaces:**
- Consumes: engine `POST {services.python_api.url}/api/webrtc-listen/credential` (Task 1).
- `POST admin/active-calls/webrtc-listen` (name `admin.active-calls.webrtc-listen`, in the super-admin route group): validates `linked_id` (required, ≤128), `caller`, `callee`; 403 unless `isSuperAdmin()`; 409 `{"error":"disabled"}` unless `SystemSetting::get('webrtc_listen_enabled', false)`; mints `ListenTokenService::fromConfig()->mint($linkedId, auth()->id(), 30)`, posts it to the engine (timeout 3 s); engine 404 → 410 `{"error":"call_ended"}`; audits `call.listen.request` with `{mode:"webrtc", linked_id, wl_user, caller, callee}`; returns `{ws_url: "wss://{host}/listen-sip" (ws:// when not https), user, password, domain}`.
- `GET /listen-sip-auth` (name `listen-sip.auth`, `web` middleware only, no redirect): 204 if `auth()->user()?->isSuperAdmin()` and the switch is on; 401 for guests; 403 otherwise.
- Migration inserts `system_settings` row `webrtc_listen_enabled`, type `boolean`, value `0`, group `listen` (label "WebRTC live listening"), shown on the existing settings page.

- [ ] **Step 1:** Tests (`Http::fake` the engine): super admin 200 with user/password; admin, reseller, client 403; switch off 409; engine 404 → 410; audit row `call.listen.request` with `wl_user`; settings update clears cache so a following request is 409 immediately; `/listen-sip-auth` 204 / 401 / 403 / 403-when-disabled.
- [ ] **Step 2–5:** FAIL (`./vendor/bin/sail test --filter=WebrtcListenTest`) → implement → pass + full suite (`./vendor/bin/sail test`; the 10 pre-existing admin-login failures are known) → commit `feat(listen): WebRTC listen endpoint and nginx auth check for the super admin`.

### Task 6: nginx template

**Files:** Modify `installer/templates/nginx.conf.template`; Test `python-services/tests/test_nginx_template.py`

**Interfaces:** `location = /listen-sip { auth_request /internal/listen-sip-auth; proxy_pass http://127.0.0.1:5066; proxy_http_version 1.1; Upgrade/Connection headers; proxy_read_timeout 3600s; }` and `location = /internal/listen-sip-auth { internal; ... PHP-FPM with REQUEST_URI /listen-sip-auth, no request body, Cookie passed }`, placed before `location /ws/`.

- [ ] **Step 1:** Tests: `test_listen_sip_requires_auth_request`, `test_listen_sip_auth_location_is_internal`, `test_listen_sip_proxies_loopback_only` (`proxy_pass http://127.0.0.1:5066`).
- [ ] **Step 2–5:** FAIL → edit template → pass; `nginx -t` on the rendered template inside a throwaway `nginx:alpine`-style check if available, else note → commit `feat(listen): nginx /listen-sip behind Laravel auth`.

### Task 7: Browser — WebRTC in the listen modal

**Files:** Modify `resources/views/admin/operational-reports/active-calls.blade.php`

**Interfaces:** `window.WEBRTC_LISTEN_ENABLED` (from `SystemSetting`), `window.WEBRTC_LISTEN_URL` (route). In `listenModal()`: `startWebrtc(call)` fetches credentials, creates `JsSIP.UA({sockets:[new JsSIP.WebSocketInterface(ws_url)], uri:"sip:"+user+"@"+domain, password, register:false})`, calls `sip:listen@<domain>` with `mediaConstraints:{audio:false,video:false}`, `rtcOfferConstraints:{offerToReceiveAudio:true}`; plays the remote track in an `<audio autoplay>`; shows state and `getStats()` packetsReceived / packetsLost every second; if not confirmed within 5 s shows "Use classic listen" which calls the existing `start()`. `stop()` terminates the session. JsSIP from jsDelivr pinned version with `integrity` + `crossorigin`.

- [ ] **Step 1:** Render the page for a super admin in a feature test and assert the JsSIP script tag has `integrity=`, `WEBRTC_LISTEN_URL` is set, and the classic `LISTEN_TOKEN_URL` is still present (render-and-grep, per project practice for Blade x-data changes).
- [ ] **Step 2–5:** FAIL → implement → pass → commit `feat(listen): listen over WebRTC from the Active Calls page, classic listen as fallback`.

### Task 8: End-to-end test in Docker

**Files:** Create `docker/sipp/run-webrtc-listen.sh`, `docker/webrtc-test/listen.mjs` (+ `package.json` pinning `jssip` and `playwright`)

**Interfaces:** reuses `e2e_fixture.php up/down` and the SIPp image; carrier answers and plays audio (`play_pcap_audio` with the SIPp image's bundled G.711 pcap); the browser runs in `mcr.microsoft.com/playwright` on network `rswitch_sail`, gets a credential from the engine endpoint (token minted with `php artisan tinker` via `ListenTokenService`), connects `ws://<freeswitch>:5066`.

- [ ] **Step 1:** Script asserts: (a) listener answered and `inbound-rtp` packetsReceived > 100 and audioLevel > 0 after 5 s; (b) Active Calls API still shows exactly 1 call; (c) audit rows request/start/stop present with the same `wl_user`; (d) the same credential reused → call fails (401/403/404); (e) a fresh credential after 61 s → fails; (f) a credential sent as REGISTER/INVITE to the internal profile (5060) → 403; (g) a valid credential dialling `sip:99912345@...` → still only eavesdrop, carrier SIPp receives no second INVITE; (h) 6th concurrent listener refused.
- [ ] **Step 2:** Run → FAIL before Tasks 1–4 are present (or run after; the script itself is the test).
- [ ] **Step 3:** Fix whatever the script exposes (expected: sofia WebRTC parameters).
- [ ] **Step 4:** `docker/sipp/run-webrtc-listen.sh` → all PASS; `docker/sipp/run-e2e.sh` still all PASS.
- [ ] **Step 5:** Commit `test(listen): end-to-end WebRTC listening with headless Chromium`.

### Task 9: Deploy to RG (only on the user's explicit go for the ~03:00 window)

- [ ] Ship code + FS config; `fs_cli reloadxml`; `sofia profile webrtc start`; check `internal`/`external` untouched and calls flowing.
- [ ] Run migration for the setting row only (no other pending migrations; never plain `artisan migrate` on RG — run this one file with `--path`).
- [ ] nginx: add the two locations, `nginx -t`, `nginx -s reload`.
- [ ] `supervisorctl restart rswitch-api rswitch-celery` together with `0942154`; then the in-flight CDR check and refunds as before.
- [ ] Verify: `/listen-sip` without login → 401; switch off → modal uses classic; super admin switches on, listens to a live call, audit rows present; Active Calls count unaffected.
