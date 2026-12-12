# KYC Provisioning API — operator notes

The RG KYC portal (separate server) calls rSwitch when a KYC admin approves a customer. rSwitch
creates the client and its SIP accounts. Design: `docs/superpowers/specs/2026-12-12-kyc-provisioning-api-design.md`.

## Documentation

Developer reference (endpoints, examples, errors): `resources/docs/kyc-api-reference.html`, served to super
admins at **Admin Management → KYC API Users → API documentation** (`/admin/kyc-api-clients/docs`). API users
are added and edited in a modal on that list page.

## Authentication

`POST /api/kyc/auth/token` with `{"username": "...", "password": "..."}` from a whitelisted IP returns
`{"access_token": "<JWT>", "token_type": "Bearer", "expires_in": 900}`. Every other call sends
`Authorization: Bearer <JWT>`. The JWT is HS256, signed with a key derived from `APP_KEY`, with `iss` =
`APP_URL`, `aud` = `kyc-api`, a 15-minute `exp`, and the API user's `token_version`. Setting a new password
or disabling the user bumps `token_version`, which cancels its tokens at once. **Rotating `APP_KEY` also
cancels every token** (callers just log in again). Login: 10 tries a minute per IP, and per username
counting only whitelisted IPs, so an outsider cannot lock the KYC server out.

API users are only for this API: they live in `kyc_api_clients`, not `users`, and cannot log in to any page.

## Endpoints (all under `/api/kyc`, all need `Authorization: Bearer <JWT from /auth/token>`)

| Method & path | What it does |
|---|---|
| `POST /accounts` | Create client + SIP accounts (or add SIPs to a known NID). Passwords returned once. Needs `Idempotency-Key`. |
| `POST /sip-accounts/{number}/reset-password` | New SIP password (returned once); drops live registrations. Only for SIPs the API created. |
| `GET /numbers/{number}` | `{number, free, reason}` — reason `sip_account`, `did` (any BD form) or `outside_range`; null when free. |
| `POST /numbers/check` | `{"numbers": [...]}` up to 50 strings, no repeats → `{data: [{number, free, reason}]}` in the order sent. |
| `GET /numbers/available?from=&count=` | Up to `count` (1-50, default 10) free numbers ≥ `from`, same width and leading zero, inside the reseller range holding `from` (422 if outside). |
| `GET /numbers/ranges` | `{limited, ranges: [{start, end}]}` — the reseller's SIP ranges; none = no limit (direct clients). |
| `GET /numbers/next?from=` | First free number ≥ `from`, same width, inside the reseller's SIP ranges if it has any (no limit for direct clients). |
| `GET /accounts` | SIP accounts the API created. Never contains passwords. |

## Switching it on

1. **API user** — rSwitch super admin → sidebar **Admin Management → KYC API Users** (also linked from
   System Settings → KYC API) → **New API user**: a name, a username, a typed or generated password and the KYC
   server's **public** IP(s). rSwitch then shows, once, the lines for the KYC portal `.env`:
   `BILLING_API_URL`, `BILLING_API_USERNAME`, `BILLING_API_PASSWORD`; run `php artisan config:cache` there.
   rSwitch keeps only the password hash. The list page also sets a **New password**, disables or deletes users.
   *Upgrading a server from the token + signing version* (RG, Dec 2026): copy the code, `php artisan migrate
   --force` (migration `000006` adds `username`/`password`/`token_version`, derives the username from the name —
   "KYC portal" → `kyc_portal` — and drops `token_sha256`/`signing_secret`), then set a password for that user
   and give it to the KYC portal along with its `BillingClient` change (`docs/kyc-portal-billingclient-jwt.md`).
   Until both sides are updated the KYC portal's calls get 401.
2. **Settings** — rSwitch admin → System Settings → **KYC API**: reseller (or **No reseller — direct clients**: clients go
   under the oldest active super admin, like any client without a reseller, and use the Default Currency setting), rate group, channels per SIP (default 2),
   max SIP accounts per customer (default 5), signup balance, codecs, then **Enable**. The card says whether the API
   is accepting requests.
3. **Migrate** — `php artisan migrate` (6 migrations: `kyc_api_accounts`, `kyc_api_idempotency`, `kyc_api_sip_accounts`,
   `signup_credit` appended to `transactions.type` (metadata-only), `kyc_api_clients` + `kyc_api_accounts.kyc_api_client_id`,
   and username/password on `kyc_api_clients`).
4. **Scheduler** — `model:prune` for `KycApiIdempotency` runs daily 03:30 (stored first-responses hold encrypted
   passwords; they are deleted after 24 h).

## Before go-live: check the client IP rSwitch sees

The IP allowlist only works if Laravel sees the KYC server's real IP. If the API hostname goes through
Cloudflare (orange cloud) or another proxy, `request()->ip()` is the proxy's IP and every call gets `403`.
Either point `BILLING_API_URL` at a DNS-only hostname, or configure trusted proxies for Cloudflare's ranges.
Check: a call from KYC must log no `kyc_api.rejected {"reason":"ip_not_allowed"}` in `storage/logs/laravel.log`.

Also: serve `/api/kyc/*` over HTTPS only (the password and the token travel in the request); the cache
store must be shared across workers (redis or database) so the login throttle is one counter.

## Responses the KYC admin may see

| Status | Message | Meaning |
|---|---|---|
| 503 | KYC API is not available. | Switched off, rate group missing, the chosen reseller not active, or no active API user |
| 403 | Forbidden. | Request not from an IP of that API user |
| 429 | Too Many Attempts. | Over 60 calls or 10 logins a minute |
| 401 | Unauthorized. | Login: wrong username/password or user disabled (`kyc_api.login_rejected`). Other calls: token missing, expired or cancelled — the KYC portal logs in again once (`kyc_api.rejected`) |
| 409 | Already provisioned. Use reset-password … | The registration was created earlier (after the 24 h replay window) |
| 409 | Idempotency-Key reused with a different request. | Same registration re-sent with other data |
| 422 | This customer already has N of M SIP accounts. | The per-customer SIP cap |
| 422 | Number X is outside the allowed range. | Reseller has SIP ranges and the number is outside them |

## Switching it off

System Settings → KYC API → untick **Enable**. Every call then answers 503 at once. To shut out one caller
only, **Disable** its API user (its tokens stop at once; its calls get 401/403; others keep working). An API user that has
created accounts cannot be deleted, only disabled, so the record of who created what stays.

## Scope rule

The API only finds, lists, changes or resets accounts it created (`kyc_api_accounts`, `kyc_api_sip_accounts`).
Accounts that existed before it — including old KYC customers imported from the previous billing — are never
touched; the only thing read from them is whether a number is taken.
