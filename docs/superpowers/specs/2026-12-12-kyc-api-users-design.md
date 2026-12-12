# KYC API users — design

Date: 2026-12-12 · Builds on `2026-12-12-kyc-provisioning-api-design.md` (deployed to RG, disabled).

## Intent

Admins manage who may call `/api/kyc/*` from the admin panel instead of editing RG's `.env`:
create a caller, give it its allowed IPs, disable it, rotate its secrets. Request signing stays
exactly as it is, and the KYC portal does not change.

## Goals / non-goals / anti-goals

- Goals: several API users, each with its own token, signing secret and IP list; managed in the
  admin panel; today's `.env` credentials keep working after the switch; every account the API
  creates records which API user created it.
- Non-goals: JWT (user decision: signing already proves the secret per request); per-user
  reseller, rate group or limits (business rules stay global in System Settings → KYC API);
  CIDR ranges (exact IPs only); scopes/permissions per endpoint.
- Anti-goals: any change the KYC portal must make; a secret readable again after it was shown;
  a way for a disabled or deleted user's credentials to still work.

## Approaches (decided)

- A. API users table, same headers, no JWT — **chosen** (user, 12 Dec).
- B. A plus a JWT exchange — rejected: needs a JWT library and a `BillingClient` change; adds
  protection only for a stolen token without its secret, which the per-request signature already covers.

## Design

**Table `kyc_api_clients`** (UI word: "API user"): `id`, `name` (unique), `token_sha256`
(char 64, unique), `signing_secret` (encrypted cast), `allowed_ips` (json array), `is_active`,
`last_used_at`, `last_used_ip`, `created_by` (user id), timestamps. `kyc_api_accounts` gains a
nullable `kyc_api_client_id`.

**Gate** (`VerifyKycApiRequest`), new order — responses unchanged:
1. Not ready → 503. Ready = master switch on + active reseller + rate group + at least one active API user.
2. Request IP not in ANY active API user's list → 403 (cheap rejection, as today).
3. Bearer token's sha256 matches no active API user → 401.
4. IP not in THAT user's list → 403.
5. Timestamp, signature (with that user's secret), replay → 401 as today.
6. Pass: the client is attached to the request; `last_used_at/ip` updated at most once a minute.

**Admin page** `/admin/kyc-api-clients`, super_admin only, linked from the KYC API settings card:
list (name, IPs, active, last used, accounts created); create (name + IPs) → shows the KYC
`.env` block (`BILLING_API_URL`, `BILLING_API_TOKEN`, `BILLING_API_SIGNING_SECRET`) **once**;
edit name/IPs; enable/disable; "New token" and "New secret" (each shown once, old one stops at
once); delete only when it never created an account, otherwise disable. Every action goes to
the audit log without secrets. IPs validated as IPv4/IPv6.

**Moving today's credentials**: command `kyc-api:import-env-client {name}` creates an API user
from `KYC_API_TOKEN_SHA256` + `KYC_API_SIGNING_SECRET` + `KYC_API_ALLOWED_IPS`, so the values
already given to KYC keep working; refuses if that token already exists. After it, the gate reads
only the table; the three `.env` lines can be removed. `kyc-api:credentials` is removed (the page
replaces it).

## Left to the builder

Blade layout following the existing admin tables; flash-once mechanics for showing secrets;
test structure following `tests/Feature/KycApi/`.
