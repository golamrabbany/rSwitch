# KYC API — username/password + JWT — design

Date: 2026-12-12 · Replaces the authentication of `2026-12-12-kyc-api-users-design.md` (token + HMAC
signing). Everything else about `/api/kyc/*` (endpoints, bodies, idempotency, business rules) stays.

## Intent

API users are separate accounts used only by servers calling the KYC API. Each has a **username and
password**; the caller exchanges them for a short-lived **JWT** and sends that JWT on every call. Every
request, including the login, must come from one of that API user's **whitelisted IPs**. API users can
never log in to rSwitch (separate table, never checked by `/login` or `/admin/login`).

## Decisions (user, 12 Dec)

- Username + password per API user; access by JWT; IP whitelist per API user.
- Per-request HMAC signing is **dropped** (JWT + IP only). Accepted trade-off: a leaked JWT works until
  it expires (15 min) but only from a whitelisted IP; body integrity relies on HTTPS; duplicate creates
  are still blocked by `Idempotency-Key`.
- The KYC portal's `BillingClient` changes (reverses "keep KYC unchanged"). The user makes KYC changes
  themselves; we supply the exact change in the docs.

## Design

**API user** (`kyc_api_clients`): `name` (label), `username` (unique, `[a-z0-9._-]`, 3–50), `password`
(bcrypt via the `hashed` cast), `token_version` (int, starts 1), `allowed_ips`, `is_active`, `last_used_*`,
`created_by`. `token_sha256` and `signing_secret` are removed. The existing row "KYC portal" becomes
username `kyc_portal` with **no password** until an admin sets one (the API is disabled on RG, so nothing breaks).

**Login** `POST /api/kyc/auth/token`, body `{"username","password"}`:
- not ready → 503; IP on no active API user → 403;
- unknown username, wrong password or disabled user → 401 `{"message":"Unauthorized."}` (one message for all);
- right credentials from an IP not on that user's list → 403;
- OK → 200 `{"access_token":"<jwt>","token_type":"Bearer","expires_in":900}`.
- Throttle: 10 attempts/min per IP and per username.

**JWT**: HS256, key = HMAC-SHA256 of a fixed label with `APP_KEY` (no new secret to manage). Claims `iss`
(app URL), `aud` `kyc-api`, `sub` (API user id), `ver` (`token_version`), `iat`, `exp` (= iat + 900),
`jti`. Accepted only with `alg` exactly HS256 (header `alg` is never trusted to choose the algorithm),
30 s clock leeway.

**Gate** for every other `/api/kyc/*` route: not ready → 503; IP on no active user → 403; missing/invalid/
expired JWT, wrong `iss`/`aud`, user not found or disabled, or `ver` ≠ current `token_version` → 401;
IP not on that user's list → 403; pass → attach the API user, touch `last_used` (≤ once/min).

**Revocation**: changing the password or disabling the user bumps `token_version`, so its JWTs stop at once.
Removing an IP takes effect at once (checked per request).

**Admin page** (Admin Management → KYC API Users): fields Name, Username, Password (typed, min 12, or
**Generate** 24 random chars), Allowed IPs. The password is shown once after save (copy box with the KYC
`.env` lines); stored hashed only. Row actions: Edit, Enable/Disable, **Set new password**, Delete (only
if no accounts). "New token"/"New secret" go away. Audit entries never contain the password.

**Removed**: HMAC/timestamp/replay checks, `kyc-api:import-env-client`, `kyc_api.legacy` config.

**KYC portal change** (documented for the user): `.env` `BILLING_API_URL`, `BILLING_API_USERNAME`,
`BILLING_API_PASSWORD`; `BillingClient` gets a token from `/kyc/auth/token`, caches it until 60 s before
`exp`, sends `Authorization: Bearer`, and on a 401 fetches a new token once and retries.
No signature headers.

## Calls made by the builder (user may override)

- **No JWT library**: HS256 is implemented in one small class (~40 lines: base64url, `hash_hmac`,
  `hash_equals`, fixed algorithm). Reason: RG is deployed by copying files, and a new Composer package
  means changing `vendor/` on a live box with 250 locally modified files; the format is simple and fully
  covered by tests (tampered signature, `alg: none`, wrong alg, expired, wrong audience, wrong version).
- JWT key derived from `APP_KEY` rather than a new `.env` secret: rotating `APP_KEY` logs every API user out,
  which is acceptable (they log in again automatically).

## Non-goals

Refresh tokens; scopes; per-user business rules; CIDR ranges; any rSwitch login for API users.
