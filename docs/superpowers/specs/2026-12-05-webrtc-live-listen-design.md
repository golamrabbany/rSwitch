# WebRTC live call listening (super admin) — design

Date: 2026-12-05 · Status: approved 2026-12-05 (option 1: deploy in the shared 03:00 engine restart) · Branch: `fix/fs-cutover-night`

## Intent

The super admin listens to live calls from the Active Calls page. Today the audio
travels FreeSWITCH → engine → browser over TCP (`mod_audio_stream` + `/ws/listen`),
so any packet loss on the admin's internet path becomes a stall: measured on
4 Dec 2026, ~1.2 % TCP retransmits on the user's path gave 200–770 ms gaps, while
every hop on RG was clean. WebRTC carries audio over UDP with a jitter buffer
built for real-time speech, so a lost packet costs 20 ms of audio, not a stall.

The user's condition: low risk. The feature must only ever listen, never place a
call, never be reachable without a logged-in super admin, and every listen must be
audited.

## Goals

- Smooth listening on an imperfect internet connection, for the **super admin
  only** (role `super_admin`; same audience as today's listening).
- Both sides of the call audible (caller and callee mixed, as `eavesdrop` gives).
- No microphone prompt, no audio ever sent towards the call.
- One click from the existing Listen button; today's listening stays available as
  a fallback.
- Every listen audited: who, which call, from which IP, start and stop.

## Non-goals

- Whisper / barge (speaking into a call). Explicitly excluded.
- Listening for admins, resellers or clients (can be widened later by changing one
  role check, after the user decides).
- Recording what is heard; listening history beyond the audit log.
- Opus or video. FreeSWITCH on RG has no Opus module; G.711 (PCMU) is used.
- Replacing the existing `mod_audio_stream` listening (it stays as the fallback).

## Anti-goals (a failure even if it "works")

- Any path from the WebRTC side to a trunk, gateway, `bridge`, or any call
  origination: one stolen credential must not be able to cost money.
- Changing the `internal` or `external` SIP profiles, or anything a customer call
  passes through.
- FreeSWITCH's WebSocket port reachable from the internet directly.
- Long-lived SIP passwords, or credentials usable on the customer profile.
- A FreeSWITCH restart to deploy, or any restart to turn it off. (Deploying needs one
  `rswitch-api` restart for the engine change — see Rollout and the open question.)

## Constraints (found in recon)

- FreeSWITCH 1.10.12 on RG: `mod_sofia`, `mod_dptools` (eavesdrop), OpenSSL 3 and
  built-in SRTP are present; no rebuild needed. No Opus, no `mod_verto`.
- **The RTP port range is global** (`switch.conf.xml` 10000–40000), not per
  profile. The earlier idea of a separate 41000–41099 range is not possible. This
  range is already open in ufw on RG, so **no firewall change** is needed.
- RG has one default route now (since 5 Dec 00:03), FreeSWITCH's IP is stable at
  `123.136.31.91` (`FS_INTERNAL_IP`), which is the media address WebRTC will use.
- No FreeSWITCH TLS certificates on RG (scrubbed from git history, Nov 2026). Not
  needed: browsers reach FreeSWITCH's WebSocket only through nginx/Cloudflare HTTPS;
  FreeSWITCH generates its own DTLS key (`dtls-srtp.pem`) on first use.
- The engine serves the SIP directory to FreeSWITCH (`fs_xml.py`, mod_xml_curl);
  the engine is a single asyncio loop — nothing here may add blocking work to it.
- Laravel already has: super-admin-only listen route + `isSuperAdmin()` check,
  audit `call.listen.start`, `SystemSetting::get()` for switches, Redis.
- Local Docker: a browser on the Mac cannot receive UDP from the FreeSWITCH
  container (Docker Desktop), so local end-to-end tests run headless Chromium
  **inside** the compose network.

## Approaches considered

| | A. FreeSWITCH WebRTC (**chosen**) | B. Engine does WebRTC (`aiortc`) | C. `mod_verto` |
|---|---|---|---|
| How | New sofia profile; browser (JsSIP) → nginx `wss` → FreeSWITCH; FreeSWITCH sends DTLS-SRTP audio straight to the browser | Engine turns today's `mod_audio_stream` feed into a WebRTC track | FreeSWITCH's own WebRTC protocol |
| Quality | Best: UDP from the switch, no extra hop | Still bound by the FS→engine hop (49/50 frames/s measured) | Same as A |
| Risk | Separate profile; customer profiles untouched | Media on the engine's single loop (the thing that froze at 20 calls/s) | Requires rebuilding FreeSWITCH on RG |

The user picked **A** (5 Dec 2026).

## Design

### 1. FreeSWITCH profile `webrtc` (new file `sip_profiles/webrtc.xml`)
- Signalling bound to loopback only: `sip-ip 127.0.0.1`, an unused loopback SIP
  port, `ws-binding 127.0.0.1:5066`. No `wss-binding` (TLS ends at nginx).
- Media: `rtp-ip` / `ext-rtp-ip` = `$${internal_sip_ip}` (RG: 123.136.31.91).
- `context webrtc-listen`, `auth-calls true`, codecs PCMU (then PCMA), no
  registration needed (the browser sends an authenticated INVITE only).
- Settings WebRTC needs from sofia (ICE/DTLS: e.g. `apply-candidate-acl`,
  `rtp-timeout`, `media_webrtc`): **builder's call**, verified by the e2e test.
- Same file in `docker/freeswitch/conf` (installer reads that directory).

### 2. Dialplan `webrtc-listen` (new `dialplan/webrtc-listen.xml`)
One extension, nothing else in the context:
- requires channel variable `listen_target_uuid` (set from the directory user,
  see 3) to be a UUID that exists (`uuid_exists`), else `hangup`;
- `limit` to **5** concurrent WebRTC listeners system-wide, else `hangup`;
- `answer`, then `eavesdrop ${listen_target_uuid}` with DTMF control disabled
  (no whisper/barge keys), then `hangup`.
No `bridge`, no `transfer`, no gateway, no `execute_extension` exists in this
context, so a valid credential can only ever eavesdrop the one call it was minted for.

### 3. One-time credentials (engine directory + Redis)
- Per click, Laravel sends the engine its existing signed 30-second listen token
  (`POST /api/webrtc-listen/credential`); the engine verifies it, resolves the call's
  caller leg itself (never a UUID from the browser) and creates the credential: user
  `wl-<16 random hex>`, password 32 random bytes, Redis `rswitch:webrtc_listen:<user>`
  JSON `{password, target_uuid, admin_id, linked_id}`, **TTL 60 s**. (Engine, not
  Laravel: Laravel's Redis keys carry a `rswitch-database-` prefix the engine does
  not use, and the engine API is reachable via nginx `/python-api/`, so the endpoint
  must demand the signed token.)
- `fs_xml.py`: when FreeSWITCH asks the directory for a `wl-…` user **and the
  request comes from the `webrtc` profile** (mod_xml_curl `sip_profile` field),
  answer with that password and user variable `listen_target_uuid`; then delete
  the key (single use). For any other profile, or a missing/expired key: not found.
  The normal SIP-account lookup must never return a `wl-` user, and the `webrtc`
  profile must never return a normal SIP account (both enforced and tested).
- Redis access in the engine uses the existing non-blocking pattern for the
  directory handler (builder confirms the handler is not on the call loop's hot
  path, or uses the async client).

### 4. nginx (template + RG)
- `location /listen-sip` → `proxy_pass http://127.0.0.1:5066` with WebSocket
  upgrade headers.
- `auth_request` to a Laravel endpoint that returns 204 only for a logged-in super
  admin (session cookie travels with the WebSocket upgrade, same origin), else
  401/403. FreeSWITCH never sees an unauthenticated connection.

### 5. Laravel
- `POST admin/active-calls/webrtc-listen` (super admin route group + in-method
  `isSuperAdmin()` check): validates the caller-leg `unique_id`, refuses when the
  switch `webrtc_listen_enabled` (`SystemSetting`, default **off**) is off, mints
  the credential (3), audits `call.listen.start` with `mode: webrtc`, client IP, and
  returns `{ws_url, user, password, domain}`.
- `GET` internal auth endpoint for nginx `auth_request` (4).
- Audit (my call, so the log shows when listening really happened): Laravel writes
  `call.listen.request` at minting (who, which call, IP, `wl-` user). The engine
  (`fs_monitor`, which already sees every channel) writes `call.listen.start` when the
  `webrtc` channel is answered and `call.listen.stop` with duration when it ends, both
  carrying the `wl-` user so request/start/stop link up. An expired or failed
  credential leaves only a request, never a dangling start.

### 6. Browser (Active Calls listen modal)
- JsSIP from a CDN, pinned version with SRI hash (same pattern as Chart.js, but
  with SRI).
- On Listen: fetch the credential, start a JsSIP UA (no REGISTER), call
  `sip:listen@<domain>` receive-only: no `getUserMedia`, offer with
  `offerToReceiveAudio` only, so the browser never asks for the microphone.
- Play the remote stream in an `<audio>` element; show connection state and live
  packet/loss counters from `getStats()`.
- If the WebRTC call fails to connect within ~5 s, offer the existing listening
  ("Use classic listen") rather than silently switching.
- The modal chooses WebRTC only when the server says the switch is on.

### 7. Tests
- Python: directory gating (wl- user only on `webrtc` profile, single use, expiry,
  never returns a normal account on `webrtc`), dialplan XML has no
  bridge/transfer/gateway and validates the UUID.
- Laravel: route is super-admin only (admin, reseller, client get 403), switch off
  → refused, audit written, credential stored with 60 s TTL; nginx auth endpoint
  204/401/403.
- End to end (local Docker, new script next to `run-e2e.sh`): SIPp call with real
  RTP between a phone and a carrier, headless Chromium in the compose network runs
  the listen page logic against FreeSWITCH, asserts audio packets received and
  non-silent levels; asserts a reused credential, an expired one, and a dial
  attempt to a real number all fail.

### 8. Rollout
1. Local Docker, all tests green.
2. RG: copy profile + dialplan + engine + Laravel + nginx; `reloadxml`,
   `sofia profile webrtc start`, `nginx -s reload` (**no FreeSWITCH restart**).
   The engine change needs an `rswitch-api` restart → at the ~03:00 trough with
   the user's OK, combined with the pending `0942154` deploy, then the usual
   in-flight CDR check/refund.
3. Switch on for the super admin; compare with classic listening on a few calls.
4. Turning it off (my call): the switch stops **new** listens instantly; listens
   already running end with their call. To end running ones at once:
   `sofia profile webrtc stop` (ops command, no restart). No ESL access is added
   to Laravel for this.

`fs_monitor` must ignore `webrtc` profile channels for Active Calls and the call
statistics, so a listener never shows up as an extra call (my call).

## Decided by the user
- Approach A (FreeSWITCH WebRTC), super admin only (5 Dec 2026).
- Deploy option 1: the engine change ships in the same ~03:00 `rswitch-api` restart as
  `0942154`, with the user's go-ahead for that night; WebRTC stays off until switched on.
- Low risk: listen-only, login before FreeSWITCH, audited, fallback kept.

## Left to the builder
Exact sofia WebRTC parameters, the loopback SIP port number, JsSIP version, the
stop-audit mechanism (engine preferred), the e2e RTP source (SIPp pcap or echo).
