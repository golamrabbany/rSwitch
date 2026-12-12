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

1. **API user** — rSwitch super admin → sidebar **Admin Management → KYC API Users** (also linked from
   System Settings → KYC API) → **New API user**: a name and the KYC server's **public** IP(s). rSwitch then shows, once, the lines for the KYC
   portal `.env`: `BILLING_API_URL`, `BILLING_API_TOKEN`, `BILLING_API_SIGNING_SECRET`; run `php artisan config:cache`
   there. rSwitch keeps only the token's SHA-256 and the secret encrypted. Each API user has its own token, secret
   and IPs; the page also disables users and issues a new token or secret (the old one stops at once).
   *Upgrading a server that used `.env` credentials (`KYC_API_*`)* — in this order, keeping the `KYC_API_*` lines
   in `.env` until step 5:
   1. copy the code, then **immediately** `php artisan migrate --force` (until the table exists, System Settings
      returns 500);
   2. `php artisan config:cache` (the import reads `kyc_api.legacy.*`, which the old cached config lacks);
   3. `php artisan kyc-api:import-env-client "KYC portal"` — the KYC server's values keep working. Between
      `migrate` and this step the API answers 503 (no API user yet);
   4. check Admin → KYC API users shows it with the right IP;
   5. only then remove the `KYC_API_*` lines and `php artisan config:cache` again. Removing them before the
      import loses the credentials, and the KYC server then needs new values.
2. **Settings** — rSwitch admin → System Settings → **KYC API**: reseller, rate group, channels per SIP (default 2),
   max SIP accounts per customer (default 5), signup balance, codecs, then **Enable**. The card says whether the API
   is accepting requests.
3. **Migrate** — `php artisan migrate` (5 migrations: `kyc_api_accounts`, `kyc_api_idempotency`, `kyc_api_sip_accounts`,
   `signup_credit` appended to `transactions.type` (metadata-only), and `kyc_api_clients` + `kyc_api_accounts.kyc_api_client_id`).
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
| 503 | KYC API is not available. | Switched off, reseller / rate group missing, or no active API user |
| 403 | Forbidden. | Request not from an IP of that API user |
| 401 | Unauthorized. | Wrong token, bad/old signature, or replayed request (reason in `laravel.log`) |
| 409 | Already provisioned. Use reset-password … | The registration was created earlier (after the 24 h replay window) |
| 409 | Idempotency-Key reused with a different request. | Same registration re-sent with other data |
| 422 | This customer already has N of M SIP accounts. | The per-customer SIP cap |
| 422 | Number X is outside the allowed range. | Reseller has SIP ranges and the number is outside them |

## Switching it off

System Settings → KYC API → untick **Enable**. Every call then answers 503 at once. To shut out one caller
only, **Disable** its API user (its calls get 401/403 at once; others keep working). An API user that has
created accounts cannot be deleted, only disabled, so the record of who created what stays.

## Scope rule

The API only finds, lists, changes or resets accounts it created (`kyc_api_accounts`, `kyc_api_sip_accounts`).
Accounts that existed before it — including old KYC customers imported from the previous billing — are never
touched; the only thing read from them is whether a number is taken.
