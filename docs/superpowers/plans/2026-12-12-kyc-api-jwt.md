# KYC API username/password + JWT Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** API users authenticate with username + password at `POST /api/kyc/auth/token`, get a 15-minute HS256 JWT, and call `/api/kyc/*` with `Authorization: Bearer <jwt>` from their whitelisted IPs; HMAC request signing is removed.

**Architecture:** `kyc_api_clients` gains `username`, hashed `password`, `token_version`; loses `token_sha256`/`signing_secret`. A small in-house `JwtCodec` (HS256 only) plus `KycApiTokens` (issue/verify, key derived from `APP_KEY`). `VerifyKycApiRequest` verifies the JWT instead of token+signature. Admin page manages passwords. Endpoints, bodies, idempotency and business rules are untouched.

**Tech Stack:** Laravel 12, PHP 8.4, MySQL 8, Blade.

**Spec:** `docs/superpowers/specs/2026-12-12-kyc-api-jwt-design.md`

## Global Constraints

- Tests: `export DB_HOST=127.0.0.1 DB_PORT=3307 REDIS_HOST=127.0.0.1; /opt/homebrew/bin/php vendor/bin/phpunit tests/Feature/KycApi`.
- Bodies stay exact: 401 `{"message":"Unauthorized."}`, 403 `{"message":"Forbidden."}`, 503 `{"message":"KYC API is not available."}`.
- JWT: header `{"alg":"HS256","typ":"JWT"}`; claims `iss` = `config('app.url')`, `aud` = `kyc-api`, `sub` (int API user id), `ver` (int), `iat`, `exp` = iat + 900, `jti` (32 hex); leeway 30 s; key = `hash_hmac('sha256', 'kyc-api-jwt-v1', <decoded APP_KEY bytes>, true)`.
- Only `alg` exactly `HS256` is accepted; the header never selects the algorithm.
- Login response: `{"access_token","token_type":"Bearer","expires_in":900}`.
- Username: `^[a-z0-9._-]{3,50}$`, unique. Password: typed ≥ 12 chars, or generated 24 chars `Str::password(24, symbols: false)`; stored with the `hashed` cast; never logged, audited or rendered after the response that showed it.
- Password change or disable → `token_version` + 1.
- No new Composer package. Nothing in `routes/web.php` or `layouts/admin.blade.php` changes (RG has server-only edits there).

## Review Focus

1. A JWT with `alg: none`, `alg: HS512`, a re-signed payload, or a valid signature but wrong `aud`/`iss` → 401 (Task 1 tests).
2. After "Set new password" or Disable, a JWT issued before → 401 at once (Task 2 + Task 3 tests).
3. Login: unknown user, wrong password and disabled user give the identical 401 body; right password from a non-whitelisted IP → 403 (Task 2 tests).
4. A JWT whose `sub` user was deleted → 401, not 500 (Task 2 test).
5. The password appears only in the one response that created/reset it — not in audit_logs, laravel.log, or later pages (Task 3 test).

---

### Task 1: Schema, model, JWT codec and token service

**Files:**
- Create: `database/migrations/2026_12_12_000006_kyc_api_clients_username_password.php`, `app/Services/KycApi/JwtCodec.php`, `app/Services/KycApi/KycApiTokens.php`
- Modify: `app/Models/KycApiClient.php`
- Test: `tests/Feature/KycApi/JwtCodecTest.php`, `tests/Feature/KycApi/KycApiClientModelTest.php` (rewrite)

**Interfaces — Produces:**
- Migration: add `username` string(50) nullable→unique, `password` string nullable, `token_version` unsigned int default 1; backfill existing rows `username` = slug of name with `_` (e.g. `kyc_portal`), de-duplicated with `_2`…; then make `username` NOT NULL; drop `token_sha256`, `signing_secret`. `down()` re-adds the two dropped columns nullable and drops the new ones.
- `KycApiClient`: casts `password => 'hashed'`; `$hidden = ['password']`; `findActiveByUsername(string $u): ?self`; `checkPassword(string $p): bool` (false when `password` null); `revokeTokens(): void` (increments `token_version`); keeps `allowsIp`, `anyActiveAllows`, `touchUsed`, `normalizeIp`, `accounts`.
- `JwtCodec`: `static encode(array $claims, string $key): string`; `static decode(string $jwt, string $key): ?array` (null on any malformed/bad-signature/alg≠HS256 input; no time checks).
- `KycApiTokens`: `issue(KycApiClient $c): array{access_token: string, token_type: string, expires_in: int}`; `verify(string $jwt): ?KycApiClient` — null unless signature OK, `iss`/`aud` match, `iat`/`exp` valid with 30 s leeway, `sub` exists, active, `ver === token_version`.

- [ ] **Step 1: Write failing tests.** `JwtCodecTest`: `test_round_trip`; `test_tampered_payload_rejected`; `test_wrong_key_rejected`; `test_alg_none_rejected` (header `{"alg":"none"}`, empty signature); `test_alg_hs512_rejected` (correctly signed with HS512); `test_malformed_rejected` (`''`, `'a.b'`, `'a.b.c.d'`, non-base64, non-JSON). Model test: `test_username_unique_and_password_hashed` (raw DB value ≠ plain, `checkPassword` true/false); `test_no_password_never_checks`; `test_find_active_by_username_ignores_disabled`; `test_revoke_tokens_bumps_version`; keep IP tests (`exact`, `any_active`, `ipv6`), `touch_used`, `hidden` (password not in `toArray`). Token tests (in `KycApiClientModelTest` or new `KycApiTokensTest`): `test_issue_and_verify`; `test_expired_rejected` (travel 900+31 s); `test_within_leeway_accepted` (travel 925 s); `test_wrong_audience_rejected`; `test_wrong_issuer_rejected`; `test_old_version_rejected_after_revoke`; `test_disabled_client_rejected`; `test_deleted_client_rejected`.
- [ ] **Step 2:** Run `--filter='JwtCodecTest|KycApiClientModelTest|KycApiTokensTest'`. Expected: FAIL (classes/columns missing).
- [ ] **Step 3:** Implement migration, model, codec, tokens. Delete `app/Services/KycApi/KycApiClientIssuer.php` only in Task 3 (still used until then).
- [ ] **Step 4:** Run the same filter. Expected: PASS.
- [ ] **Step 5:** Commit `feat(kyc-api): username/password API users and HS256 JWT`.

### Task 2: Login endpoint and JWT gate

**Files:**
- Create: `app/Http/Controllers/Api/Kyc/AuthTokenController.php`
- Modify: `app/Http/Middleware/VerifyKycApiRequest.php`, `routes/api.php`, `app/Providers/AppServiceProvider.php`, `tests/Concerns/SignsKycApiRequests.php` (→ bearer JWT), `tests/Feature/KycApi/KycApiMiddlewareTest.php` (rewrite), call sites using `timestamp:` (`KycAccountsListAndResetTest`, `KycCreateAccountTest`, `KycNumbersTest`, `KycApiClientAdminTest`)
- Test: `tests/Feature/KycApi/KycAuthTokenTest.php`

**Interfaces:**
- Route `POST /api/kyc/auth/token` → `AuthTokenController@store`, middleware `throttle:kyc-api-login` only (NOT `kyc.api`). Limiter `kyc-api-login`: `Limit::perMinute(10)->by('ip:'.ip)` and `Limit::perMinute(10)->by('user:'.strtolower(username))`.
- Controller order: not ready → 503; `! anyActiveAllows(ip)` → 403; validate `username`/`password` strings (missing → 401, not 422); `findActiveByUsername` null or `checkPassword` false → 401; `! allowsIp` → 403; 200 `issue()`. Log `kyc_api.login_rejected` with reason + ip + username (never the password).
- Gate: not ready → 503; `! anyActiveAllows(ip)` → 403; `verify(bearer)` null → 401 `bad_token`; `! allowsIp` → 403; touch + attach `kyc_api_client`. No timestamp/signature/replay.
- Test helper: `configureKycApi()` creates the client with `username = 'kyc_portal'`, `password = $this->kycPassword` (`'correct-horse-battery'`); `kycCall($method, $uri, $payload = null, $headers = [], $jsonFlags = 0)` sends `Authorization: Bearer ` + `app(KycApiTokens::class)->issue($this->kycClient)['access_token']` (headers may override); `kycSignature`/`timestamp`/`signBody` removed.

- [ ] **Step 1: Write failing tests.** `KycAuthTokenTest`: `test_login_returns_bearer_jwt_valid_for_api` (then GET `/api/kyc/numbers/09603000001` with it → 200); `test_wrong_password_unknown_user_disabled_user_identical_401`; `test_missing_fields_401`; `test_right_password_wrong_ip_403`; `test_ip_on_no_user_403_before_credentials`; `test_503_when_not_ready`; `test_login_throttled_after_10_per_minute` (11th → 429); `test_password_not_logged` (Log spy / log file has no password). `KycApiMiddlewareTest` rewrite: valid GET/POST/Bangla pass; 503; 403 other IP; 401 missing/garbage/expired bearer; `test_401_jwt_after_password_change`; `test_401_jwt_of_disabled_client` (another active client shares the IP); `test_403_valid_jwt_from_ip_of_another_client`; `test_401_jwt_of_deleted_client`; `test_client_attached_and_last_used`; `test_rejected_call_does_not_touch_last_used`; `test_old_signature_headers_are_ignored` (extra X-KYC-* headers do not matter).
- [ ] **Step 2:** Run `tests/Feature/KycApi`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement controller, route, limiter, gate, helper; update the 4 `timestamp:` call sites.
- [ ] **Step 4:** Run `tests/Feature/KycApi` except the admin/import tests still bound to Task 3 (they may fail until Task 3 — note it in the ledger). Expected: everything else PASS.
- [ ] **Step 5:** Commit `feat(kyc-api): login endpoint and JWT gate`.

### Task 3: Admin page passwords; remove token/secret leftovers

**Files:**
- Modify: `app/Http/Controllers/Admin/KycApiClientController.php`, `resources/views/admin/kyc-api-clients/{_form,_secrets,index}.blade.php`, `routes/web.php` (replace the two `rotate-*` routes by one `password` route), `app/Services/KycApi/KycApiSettings.php` (drop `parseIpList` if unused), `config/kyc_api.php` (drop `legacy`)
- Create: `app/Services/KycApi/KycApiCredentials.php` (replaces the issuer)
- Delete: `app/Services/KycApi/KycApiClientIssuer.php`, `app/Console/Commands/KycApiImportEnvClient.php`, `tests/Feature/KycApi/KycApiImportEnvClientTest.php`
- Test: `tests/Feature/KycApi/KycApiClientAdminTest.php` (rewrite secret parts)

**Interfaces:** `KycApiCredentials::generatePassword(): string`; `envBlock(string $username, ?string $password): string` → `BILLING_API_URL=<app.url>/api`, `BILLING_API_USERNAME=…`, `BILLING_API_PASSWORD=…` (password line only when given). Form fields: `name`, `username`, `password` (optional on edit), `generate_password` checkbox; create requires either a typed password (min 12, confirmed not needed) or generate. Route `POST kyc-api-clients/{kyc_api_client}/password` `.password` (typed or generated) → `revokeTokens()`; toggle to disabled → `revokeTokens()`. Flash shows the env block once (username always, password when set/generated). Audit actions `created|updated|enabled|disabled|password_changed|deleted` with name/username/IPs only.

**Note on `routes/web.php`:** RG's copy has two extra server-only lines; the deploy will edit lines in place, so keep the changed lines minimal and contiguous with the existing `kyc-api-clients` block.

- [ ] **Step 1: Write failing tests:** `test_store_with_typed_password_then_login_works`; `test_store_with_generated_password_shown_once` (24 chars in page, absent on next GET, login with it works); `test_store_requires_password_or_generate`; `test_username_rules` (uppercase/space/too short rejected, duplicate rejected); `test_set_new_password_revokes_old_jwt` (old JWT → 401, old password login → 401, new → 200); `test_disable_revokes_jwt`; `test_edit_without_password_keeps_it`; `test_audit_and_log_have_no_password`; keep `admin_role_403`, `lists`, `invalid_ip`, `ipv6`, `toggle`, `destroy_*`, sidebar tests.
- [ ] **Step 2:** Run `--filter=KycApiClientAdminTest`. Expected: FAIL.
- [ ] **Step 3:** Implement; delete issuer, import command + test, legacy config.
- [ ] **Step 4:** Run `tests/Feature/KycApi`. Expected: all PASS.
- [ ] **Step 5:** Commit `feat(kyc-api): admin page manages usernames and passwords`.

### Task 4: Docs and KYC portal change

**Files:** `docs/kyc-api.md`, `docs/kyc-api-reference.html` (setup, API users table, replace "Signing" with "Log in and call", code samples PHP + shell, error table, meta search), `.env.example` (drop `KYC_API_*` lines), plus a new `docs/kyc-portal-billingclient-jwt.md` with the exact `BillingClient` change for the user to apply in the KYC repo (token fetch, cache until exp − 60 s, Bearer header, single retry on 401, remove signing).

- [ ] **Step 1:** Write docs. Shell sample must be run once against `php artisan serve` locally with a test API user and its output checked.
- [ ] **Step 2:** Full suite `/opt/homebrew/bin/php vendor/bin/phpunit`. Expected: only the 10 known pre-existing failures (Auth ×7, Registration, UserManagement "admin can create user", ExampleTest) + 1 risky.
- [ ] **Step 3:** Commit `docs(kyc-api): JWT authentication`.

## RG rollout (needs the user's "deploy")

API is disabled on RG, so no live caller breaks. Copy files with base-hash gate; `routes/web.php` edited in place (swap the two rotate lines); delete removed files; `migrate --force` (000006 on the tiny `kyc_api_clients`); `config:cache`; render-check the admin page; then the admin sets a password for `kyc_portal` and gives the KYC developer the three lines.
