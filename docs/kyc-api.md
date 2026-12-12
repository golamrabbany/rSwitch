# KYC Provisioning API — operator notes

The RG KYC portal (separate server) calls rSwitch when a KYC admin approves a customer. rSwitch
creates the client and its SIP accounts. Design: `docs/superpowers/specs/2026-12-12-kyc-provisioning-api-design.md`.

## Endpoints (all under `/api/kyc`, all signed)

| Method & path | What it does |
|---|---|
| `POST /accounts` | Create client + SIP accounts (or add SIPs to a known NID). Passwords returned once. Needs `Idempotency-Key`. |
| `POST /sip-accounts/{number}/reset-password` | New SIP password (returned once); drops live registrations. Only for SIPs the API created. |
| `GET /numbers/{number}` | `{number, free}` — taken = held by any SIP account or used as a DID. |
| `GET /numbers/next?from=` | First free number ≥ `from`, same width, inside the reseller's SIP ranges if it has any. |
| `GET /accounts` | SIP accounts the API created. Never contains passwords. |

## Switching it on

1. **Credentials** — on rSwitch: `php artisan kyc-api:credentials`. It prints two blocks:
   - rSwitch `.env`: `KYC_API_TOKEN_SHA256`, `KYC_API_SIGNING_SECRET`, and set `KYC_API_ALLOWED_IPS` to the KYC
     server's **public** IP (comma-separate several).
   - KYC portal `.env`: `BILLING_API_TOKEN`, `BILLING_API_SIGNING_SECRET`, plus `BILLING_API_URL=https://<rswitch-host>/api`.
   Then `php artisan config:cache` on both servers. The token is never stored on rSwitch, only its SHA-256.
2. **Settings** — rSwitch admin → System Settings → **KYC API**: reseller, rate group, channels per SIP (default 2),
   max SIP accounts per customer (default 5), signup balance, codecs, then **Enable**. The card says whether the API
   is accepting requests.
3. **Migrate** — `php artisan migrate` (4 migrations: `kyc_api_accounts`, `kyc_api_idempotency`, `kyc_api_sip_accounts`,
   and `signup_credit` appended to `transactions.type`, a metadata-only change).
4. **Scheduler** — `model:prune` for `KycApiIdempotency` runs daily 03:30 (stored first-responses hold encrypted
   passwords; they are deleted after 24 h).

## Before go-live: check the client IP rSwitch sees

The IP allowlist only works if Laravel sees the KYC server's real IP. If the API hostname goes through
Cloudflare (orange cloud) or another proxy, `request()->ip()` is the proxy's IP and every call gets `403`.
Either point `BILLING_API_URL` at a DNS-only hostname, or configure trusted proxies for Cloudflare's ranges.
Check: a call from KYC must log no `kyc_api.rejected {"reason":"ip_not_allowed"}` in `storage/logs/laravel.log`.

Also: serve `/api/kyc/*` over HTTPS only; the cache store must be shared across workers (redis or database,
not `array`/`file`) or replay protection is per-process.

## Responses the KYC admin may see

| Status | Message | Meaning |
|---|---|---|
| 503 | KYC API is not available. | Switched off, or reseller / rate group / `.env` values missing |
| 403 | Forbidden. | Request not from an allowed IP |
| 401 | Unauthorized. | Wrong token, bad/old signature, or replayed request (reason in `laravel.log`) |
| 409 | Already provisioned. Use reset-password … | The registration was created earlier (after the 24 h replay window) |
| 409 | Idempotency-Key reused with a different request. | Same registration re-sent with other data |
| 422 | This customer already has N of M SIP accounts. | The per-customer SIP cap |
| 422 | Number X is outside the allowed range. | Reseller has SIP ranges and the number is outside them |

## Switching it off

System Settings → KYC API → untick **Enable**. Every call then answers 503 at once. To revoke the KYC
server entirely, also clear `KYC_API_TOKEN_SHA256` and run `php artisan config:cache`.

## Scope rule

The API only finds, lists, changes or resets accounts it created (`kyc_api_accounts`, `kyc_api_sip_accounts`).
Accounts that existed before it — including old KYC customers imported from the previous billing — are never
touched; the only thing read from them is whether a number is taken.
