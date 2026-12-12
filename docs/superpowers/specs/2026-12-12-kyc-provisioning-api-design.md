# KYC Provisioning API — design

Date: 2026-12-12 · Status: draft, awaiting approval

## Intent

The RG KYC portal (`kyc.pacevoice.net`, a separate Laravel 10 app on **another server/IP**) collects customer
sign-ups and NID documents. When a KYC admin approves a registration, a client account and one SIP account
per approved number must be created in rSwitch automatically.

The KYC portal used to write straight into the old billing database (`second_mysql`). That connection has
been removed (KYC commits `46973a2`, `48aef67`); the portal now calls an HTTP API through one class,
`app/Services/Billing/BillingClient.php` in the KYC repo. **That class is the contract.** rSwitch must
implement it. Where this doc and that class disagree, the class wins unless this doc says otherwise.

Why an API and not a DB connection: the KYC server never holds billing DB credentials, and rSwitch keeps
its own rules (hierarchy path, rate groups, FreeSWITCH provisioning, audit log).

## Goals

- KYC approval creates a working, rated, callable client and SIP accounts in rSwitch, in one call.
- KYC can check whether a number is free, and find the next free one.
- KYC can list the accounts it created, and reset a SIP password for a support case.
- The API is usable **only** by the KYC server, and a copied, altered or replayed request is refused.

## Non-goals

- No KYC document (NID image) transfer. rSwitch stores the profile fields only.
- No payment, top-up or rate changes through this API. The only money movement is the signup balance that
  rSwitch itself defines (see KYC settings), credited once per new client.
- No delete or suspend endpoint. Those stay manual in the rSwitch admin.
- No use of the existing Sanctum `/api/v1` user tokens for this integration.

## Anti-goals (a failure even if it works)

- Any endpoint that returns SIP or portal passwords except the one response that created or reset them.
- A retry after a timeout creating a second client or a second SIP account for the same registration.
- The API failing open: if any credential or setting is missing, every KYC route answers 503.
- KYC being able to touch accounts it did not create (reset/list scoped to KYC-created accounts).

## Approaches considered

| | Approach | Trade-off |
|---|---|---|
| A | Dedicated bearer token + IP allowlist + rate limit + audit | Simple; a leaked token is usable from the allowed IP; no tamper/replay protection beyond TLS |
| **B (chosen)** | **A + HMAC request signing with timestamp and replay cache** | Request cannot be forged, altered or replayed; leaked token alone is useless. Costs one Guzzle middleware in KYC (already written) |
| C | Mutual TLS at nginx | Strongest, but certificate issuing/rotation on two servers for one integration |

The user chose **B**.

## Contract (from the KYC `BillingClient`)

Base URL configured in KYC as `BILLING_API_URL=https://<rswitch-host>/api`. Routes below are under `/api`.

| Method & path | Purpose | Response |
|---|---|---|
| `POST /kyc/accounts` | Create client + SIP accounts | `201 { account: {code, login, password\|null}, sip_accounts: [{number, secret}, …] }` — `sip_accounts` in the same order as `numbers` |
| `POST /kyc/sip-accounts/{number}/reset-password` | New SIP password | `200 { number, secret }` |
| `GET /kyc/numbers/{number}` | Is it free? | `200 { number, free: bool }` |
| `GET /kyc/numbers/next?from=` | First free number ≥ from, same width | `200 { number }`; `404 {message}` if none within the search cap |
| `GET /kyc/accounts` | KYC-created SIP accounts | `200 { data: [{number, customer, login, account_code, last_ip, source, created_at}] }` — **no passwords** |

Errors: non-2xx with `{ "message": "..." }` (safe to show a KYC admin; no internals).

`POST /kyc/accounts` body: `reference` (`kyc-{id}`), `nid`, `full_name`, `phone`, `email`, `present_address`,
`permanent_address`, `registration_type`, `company_name`, `account_limit`, `numbers[]`, `source`.
Header `Idempotency-Key: kyc-registration-{id}`.

## Security (approach B)

One middleware, `kyc.api`, on every KYC route, checks in this order and stops at the first failure:

1. **Enabled** — `.env` secrets and allowed IPs set, `kyc_api.enabled` on, parent and rate group set → else `503`.
2. **IP allowlist** — `request()->ip()` must be in `KYC_API_ALLOWED_IPS` (comma-separated exact IPs) → else `403`.
3. **Token** — `Authorization: Bearer <token>`; `hash_equals(KYC_API_TOKEN_SHA256, sha256(token))`. rSwitch
   stores only the hash, never the token → else `401`.
4. **Timestamp** — `X-KYC-Timestamp` within ±300 s of server time → else `401`.
5. **Signature** — `X-KYC-Signature` must equal
   `hex(HMAC-SHA256(KYC_API_SIGNING_SECRET, METHOD \n PATH[?QUERY] \n TIMESTAMP \n RAW_BODY))`, compared with
   `hash_equals`. PATH is the raw request URI as received (`$request->getRequestUri()`, includes `/api`);
   RAW_BODY is `$request->getContent()` (`''` for GET) → else `401`.
6. **Replay** — `Cache::add('kycapi:sig:'.$signature, 1, 600)` on the Redis store; if it already existed → `401`.

All 401s give the same message (`Unauthorized.`); the real reason goes to the log with the source IP, never
the token, signature secret or body. Routes also get `throttle` (60/min keyed by IP).

**Cloudflare / real IP (deploy blocker to verify):** RG has shown Cloudflare 521 pages before. If the API
hostname is proxied by Cloudflare, `request()->ip()` is a Cloudflare IP and step 2 is meaningless. Before go-live,
either point the API at a DNS-only (grey-cloud) hostname, or configure trusted proxies to Cloudflare's ranges
so the real client IP is used. rSwitch currently configures no trusted proxies. HTTPS only: the KYC URL must be
`https://`; nginx must not serve these routes over plain HTTP.

**Credentials:** an artisan command `kyc-api:credentials` generates a 48-char random token and a 64-char random
signing secret, prints both once (for KYC's `.env`) and the token's SHA-256 (for rSwitch's `.env`).

## Behaviour

### `POST /kyc/accounts`

**Idempotency** — table `kyc_api_idempotency` (`key` unique, `request_hash`, `status_code`, `response`
*encrypted*, `created_at`, `completed_at`). `request_hash` = SHA-256 of the raw body.
- New key: insert row (response null = in progress) **before** doing work; the unique index makes concurrent
  duplicates fail → `409 "Already in progress, try again shortly."`.
- Existing key, different `request_hash` → `409 "Idempotency-Key reused with a different request."`.
- Existing key, completed, < 24 h old → return the stored status and response unchanged (passwords included).
- Existing key, still in progress → `409` as above. A row stuck in progress > 10 min (crashed worker) is treated as
  absent and retried.
- Failure (4xx/5xx) → delete the row so the admin can retry.
- Daily scheduled purge deletes rows older than 24 h (stored passwords disappear with them).
- After 24 h, a retry for an already-provisioned registration is caught by the `reference` check below.

**Validation** — `numbers`: 1–20 items, each `^[0-9]{6,20}$`, distinct. `nid`: required, digits, 10–17.
`full_name`, `phone` required. `email` nullable email. Others nullable strings, trimmed, length-capped.

**Already provisioned** — table `kyc_api_accounts` (`reference` unique, `user_id`, `nid`, `source`,
timestamps) maps a KYC registration to its rSwitch client. If `reference` exists and the idempotency row is gone,
answer `409 "Already provisioned. Use reset-password to issue new SIP passwords."` — never create twice.

**Customer** — *user rule: if the NID is already known, do not create a client, only add SIP accounts.*
Find an existing client **created by this API** by NID: `kyc_api_accounts.nid = nid` (one row per
registration; a reused client gets a second row with the new `reference`). Found → reuse it,
`account.password = null`. Not found → create:

**Start fresh — never touch pre-existing accounts** (user decision 2026-12-12). No backfill. Clients and SIP
accounts that existed before this API (old KYC imports, CyberNest, manual) are never looked up as "the customer",
never modified, never listed and never reset by this API — even if their `kyc_profiles.id_number` equals the NID.
The only way the API "sees" them is the read-only number check: a number held by any SIP account is taken.
Consequence accepted by the user: an old KYC customer who registers again gets a new client, and the 5-SIP cap
counts only API-created SIP accounts.

| `users` field | value |
|---|---|
| `name` | `full_name` (or `company_name` for company registrations, if present) |
| `username` | first assigned number; if taken by another user, `kyc` + registration id |
| `email` | KYC email if no other user has it, else `NULL` |
| `contact_email`, `phone`, `company_name` | from payload |
| `password` | random 12-char alphanumeric, `Hash::make`; plaintext returned once |
| `role` / `parent_id` | `client` / setting `kyc_api.parent_id` (must be an active reseller, checked → else 503) |
| `status` / `kyc_status` / `kyc_verified_at` | `active` / `approved` / now |
| `billing_type` / `balance` / `credit_limit` | `prepaid` / 0 / 0, then `signup_balance` (if > 0) credited through `BalanceService::credit()` in the same transaction, type/reference marking it a KYC signup credit (add the enum value if `transactions.type` lacks one), `createdBy` null, description `KYC signup balance (kyc-{id})` |
| `currency` | parent's currency, default `BDT` |
| `rate_group_id` | setting `kyc_api.rate_group_id` (must exist → else 503) |
| `max_channels` | `channels_per_sip` × number of SIP accounts; raised by the same amount when a reused client gets more numbers, so the reseller pool rule (Σ SIP channels ≤ client channels) holds |

*Calls made after the builder check (the user may override):*
- **`account_limit`** is accepted and ignored: the limit is rSwitch's `max_sip_per_customer`.
- **SIP cap** — existing SIP count of the client + requested numbers > `max_sip_per_customer` → `422 "This customer already has N of M SIP accounts."`, nothing created (all-or-nothing).
- **Number ranges:** if the parent reseller has `sip_ranges`, every requested number must fall inside them (else `422` naming the number), and a substitute is only searched for inside the same range. No `sip_ranges` → no range restriction. This follows the rule the reseller SIP form already enforces (`Reseller/SipAccountController.php` ~line 119).

`kyc_profiles`: `account_type` individual/company from `registration_type`; `full_name`; `contact_person` = full
name for companies; `phone`; `address_line1` = present address; `address_line2` = permanent address; `city` = `''`;
`country` = `BD`; `id_type` = `national_id`; `id_number` = NID; `submitted_at`, `reviewed_at` = now.

**Numbers** — for each requested number in order: if `sip_accounts.username` is free use it; else the next free
number of the same width (same rule as `/kyc/numbers/next`). Never hand out the same number twice in one request.

**SIP account** per number: `username` = number, `password` random 16-char alphanumeric, `auth_type` password,
`caller_id_name`/`caller_id_number` = number,
`allow_p2p` true, `status` active, `max_channels` = `channels_per_sip`, `codec_allow` = `codecs` setting.

**Atomicity** — user, profile, SIP rows and `kyc_api_accounts` row in one DB transaction (number lookups use
`lockForUpdate`/unique-index retry so two concurrent approvals can't take the same number). FreeSWITCH
provisioning (`SipProvisioningService::provision(..., skipReload: true)` then one reload) runs **after commit**;
a provisioning failure is logged and does **not** fail the response (accounts exist; FS reads them via
mod_xml_curl at registration time anyway).

**Audit** — `AuditService::logAction('kyc_api.account_created', $user, [...])` with reference, numbers, source;
never passwords.

**Response** — `account.code` = rSwitch user id (string), `account.login` = username.

### `POST /kyc/sip-accounts/{number}/reset-password`

Only for SIP accounts whose user is in `kyc_api_accounts` → else `404` (no hint whether the number exists).
New random 16-char secret, save, re-provision, audit `kyc_api.sip_password_reset`. Not idempotent.

### `GET /kyc/numbers/{number}` and `/kyc/numbers/next`

Validated `^[0-9]{6,20}$`. Free = no `sip_accounts.username` equal to it. `next` walks upward from `from`
keeping width (leading zeros kept), checking in batches, capped at 10,000 steps → `404` past the cap.

### `GET /kyc/accounts`

SIP accounts of users in `kyc_api_accounts`: `number` = SIP username, `customer` = user name, `login` = user
username, `account_code` = user id, `last_ip` = `last_registered_ip`, `source`, `created_at`. No pagination in
v1 (KYC reads one list); ordered newest first.

## Configuration

**Secrets stay in rSwitch `.env`** (never editable from the web UI, so an admin-panel compromise cannot open the API):

```
KYC_API_TOKEN_SHA256=
KYC_API_SIGNING_SECRET=
KYC_API_ALLOWED_IPS=          # the KYC server's public IP(s)
```

**Business rules are defined in rSwitch** (user decision 2026-12-12), as a "KYC API" group on the existing
System Settings page (`SystemSetting`, super_admin only, changes audited):

| Setting | Default | Meaning |
|---|---|---|
| `kyc_api.enabled` | off | master switch; off → every KYC route 503 |
| `kyc_api.parent_id` | — | reseller the KYC clients go under (must be an active reseller) |
| `kyc_api.rate_group_id` | — | rate group of new KYC clients |
| `kyc_api.channels_per_sip` | **2** | `max_channels` of each SIP account |
| `kyc_api.max_sip_per_customer` | **5** | most SIP accounts one KYC customer (NID) may hold, in total |
| `kyc_api.signup_balance` | 0 | credited once when a new client is created (not when SIPs are added to an existing one) |
| `kyc_api.codecs` | `ulaw,alaw,g729` | SIP `codec_allow` |

The API stays 503 until enabled with a parent and rate group set. Settings are read per request, so a change
applies to the next approval with no deploy.

## Left to the builder

Controller/service split, file names, migration names, exact log wording, test layout. Tests must cover: each
security step's rejection (IP, token, stale timestamp, bad signature, replay); idempotent replay returns
identical body; key reuse with a different body → 409; concurrent in-progress → 409; existing NID reuses client;
taken number → next free; 6th SIP for one NID → 422 and nothing created; signup balance credited once for a new client and not for a reused one; reset scoped to KYC accounts; a pre-existing client whose KYC profile has the same NID is neither reused nor modified (a new client is created); list never contains `password`/`secret`; 503 when unconfigured.
A cross-check test signs a request with the exact formula from the KYC `BillingClient::signature()`.
