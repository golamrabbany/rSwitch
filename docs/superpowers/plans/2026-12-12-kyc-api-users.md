# KYC API Users Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Callers of `/api/kyc/*` become "API users" managed in the admin panel (own token, signing secret, allowed IPs), replacing the `.env` credentials, with signing unchanged and the KYC portal untouched.

**Architecture:** New table `kyc_api_clients` + model; `VerifyKycApiRequest` resolves the caller from the bearer token's SHA-256 and checks that caller's IPs and secret; a super-admin CRUD page issues secrets shown once; a one-off command imports today's `.env` credentials as the first API user.

**Tech Stack:** Laravel 12, PHP 8.4, MySQL 8, Blade + Tailwind admin layout.

**Spec:** `docs/superpowers/specs/2026-12-12-kyc-api-users-design.md`

## Global Constraints

- Tests: `/opt/homebrew/bin/php vendor/bin/phpunit tests/Feature/KycApi` (MySQL `testing` DB; MAMP `php` is too old).
- Request headers, signing string, status codes and bodies of `/api/kyc/*` do not change: 401 body is exactly `{"message":"Unauthorized."}`, 403 `{"message":"Forbidden."}`, 503 `{"message":"KYC API is not available."}`.
- Token: 48 chars `Str::random(48)`, stored only as `hash('sha256', $token)`. Secret: `bin2hex(random_bytes(32))`, stored with the `encrypted` cast. Neither is ever logged, audited, or rendered after the response that created it.
- IPs: exact IPv4/IPv6 (`filter_var(..., FILTER_VALIDATE_IP)`), no CIDR.
- UI word is "API user"; code word is `KycApiClient` / `kyc_api_clients`.
- Page is super_admin only (route group `role:super_admin`, `routes/web.php:52`).
- Nothing changes on the KYC portal.

## Review Focus

1. A token of a DISABLED API user, or a token from an IP on another user's list → 401/403, never a pass (tests in Task 2).
2. After "New secret" the old secret fails at once, and after "New token" the old token fails at once (Task 4 tests).
3. Secrets appear in exactly one response: not on the next page load, not in `audit_logs`, not in `laravel.log` (Task 4 tests).
4. Deleting an API user that created accounts is refused; disabling works (Task 4 test).
5. `last_used_at` updates at most once a minute per user, so a burst is not a write per request (Task 2 test).

---

### Task 1: Table, model, issuing secrets

**Files:**
- Create: `database/migrations/2026_12_12_000005_create_kyc_api_clients_table.php`
- Create: `app/Models/KycApiClient.php`
- Create: `app/Services/KycApi/KycApiClientIssuer.php`
- Test: `tests/Feature/KycApi/KycApiClientModelTest.php`

**Interfaces — Produces:**
- Table `kyc_api_clients`: `id`, `name` string(100) unique, `token_sha256` char(64) unique, `signing_secret` text, `allowed_ips` json, `is_active` bool default true, `last_used_at` nullable timestamp, `last_used_ip` nullable string(45), `created_by` nullable foreignId→users nullOnDelete, timestamps. Same migration: `kyc_api_accounts.kyc_api_client_id` nullable foreignId→kyc_api_clients nullOnDelete (after `user_id`).
- `KycApiClient`: casts `signing_secret => 'encrypted'`, `allowed_ips => 'array'`, `is_active => 'boolean'`, `last_used_at => 'datetime'`; `$hidden = ['signing_secret', 'token_sha256']`; `static findActiveByToken(string $token): ?self`; `allowsIp(string $ip): bool`; `static anyActiveAllows(string $ip): bool`; `accounts(): HasMany` (KycApiAccount); `touchUsed(string $ip): void` (writes only if `last_used_at` null or older than 60 s).
- `KycApiClientIssuer`: `create(string $name, array $ips, ?int $createdBy): array{0: KycApiClient, 1: string $token, 2: string $secret}`; `rotateToken(KycApiClient $c): string`; `rotateSecret(KycApiClient $c): string`; `static envBlock(string $token, string $secret): string` → the three KYC lines `BILLING_API_URL=<config('app.url')>/api`, `BILLING_API_TOKEN=…`, `BILLING_API_SIGNING_SECRET=…`.

- [ ] **Step 1: Write the failing tests** — `test_create_stores_hash_and_encrypted_secret` (row's `token_sha256 === hash('sha256',$token)`, raw DB `signing_secret` ≠ `$secret`, model attribute === `$secret`, `strlen($token)===48`, `strlen($secret)===64`); `test_find_active_by_token_ignores_disabled_and_unknown`; `test_allows_ip_exact_match_only` (`['10.0.0.1']` allows `10.0.0.1`, refuses `10.0.0.10`); `test_rotate_token_invalidates_old`; `test_rotate_secret_changes_secret`; `test_touch_used_writes_at_most_once_a_minute` (travel +30 s → unchanged; +61 s → updated); `test_secret_and_hash_not_in_to_array`; `test_env_block_contains_three_lines`.
- [ ] **Step 2:** Run `--filter=KycApiClientModelTest`. Expected: FAIL (class not found).
- [ ] **Step 3:** Implement migration, model, issuer as above.
- [ ] **Step 4:** Run the filter. Expected: PASS, 8 tests.
- [ ] **Step 5:** Commit `feat(kyc-api): API users table and issuer`.

### Task 2: Gate and readiness read API users

**Files:**
- Modify: `app/Http/Middleware/VerifyKycApiRequest.php`, `app/Services/KycApi/KycApiSettings.php`, `config/kyc_api.php`, `tests/Concerns/SignsKycApiRequests.php`
- Modify tests: `tests/Feature/KycApi/KycApiMiddlewareTest.php`, `tests/Feature/KycApi/KycApiSettingsTest.php`

**Interfaces:**
- Consumes: Task 1 `KycApiClient`.
- Produces: request attribute `kyc_api_client` (the `KycApiClient`) set on pass; `KycApiSettings::isReady()` = switch on + active reseller + rate group + `KycApiClient::where('is_active', true)->exists()`. `KycApiSettings::allowedIps/tokenSha256/signingSecret/parseIpList` removed. `config/kyc_api.php` keeps the three env keys only under a `legacy` sub-array (`legacy.token_sha256`, `legacy.signing_secret`, `legacy.allowed_ips`) for Task 3's import.
- Helper: `configureKycApi()` creates an active `KycApiClient` with `token_sha256 = hash('sha256',$this->kycToken)`, `signing_secret = $this->kycSecret`, `allowed_ips = [$this->kycIp]`, stored in `$this->kycClient`; no `config([...])` for secrets.

Gate order: not ready → 503; `! KycApiClient::anyActiveAllows(ip)` → 403; `findActiveByToken` null → 401 `bad_token`; `! $client->allowsIp(ip)` → 403 `ip_not_for_client`; timestamp; signature with `$client->signing_secret`; replay; then `touchUsed(ip)`, set attribute, pass. Log context adds `client_id` when known.

- [ ] **Step 1: Write the failing tests** in `KycApiMiddlewareTest`: `test_401_token_of_disabled_client`; `test_403_valid_token_from_ip_of_another_client` (second client B with IP `10.8.8.8`, request from `10.8.8.8` with A's token → 403); `test_two_clients_each_sign_with_own_secret` (B's token + B's secret from B's IP → 200; B's token + A's secret → 401); `test_pass_sets_last_used`; `test_client_attached_to_request` (probe route returns `request()->attributes->get('kyc_api_client')->id`). In `KycApiSettingsTest`: replace `test_not_ready_without_allowed_ips` by `test_not_ready_without_active_client`; delete `test_allowed_ips_parsed_from_env_list`. All existing middleware tests stay unchanged and must pass via the new helper.
- [ ] **Step 2:** Run `tests/Feature/KycApi`. Expected: new tests FAIL.
- [ ] **Step 3:** Implement gate, settings, config, helper as above; update the settings card `_kyc-api.blade.php` status: drop `$envReady`, say "Not available: add an active API user" when none, with a link to `route('admin.kyc-api-clients.index')` (route lands in Task 4 — until then guard with `Route::has`).
- [ ] **Step 4:** Run `tests/Feature/KycApi`. Expected: all PASS.
- [ ] **Step 5:** Commit `feat(kyc-api): gate resolves the API user from its token`.

### Task 3: Record the creator; import `.env` credentials

**Files:**
- Modify: `app/Models/KycApiAccount.php` (fillable + `client(): BelongsTo`), `app/Services/KycApi/KycProvisioningService.php` (`createRecords` sets `kyc_api_client_id` from `request()->attributes->get('kyc_api_client')?->id`; `audit()` metadata adds `api_user` name)
- Create: `app/Console/Commands/KycApiImportEnvClient.php`
- Delete: `app/Console/Commands/KycApiCredentials.php` and its test `test_credentials_command_prints_token_secret_and_hash`
- Test: `tests/Feature/KycApi/KycCreateAccountTest.php`, `tests/Feature/KycApi/KycApiImportEnvClientTest.php`

**Interfaces:** `php artisan kyc-api:import-env-client {name}` — reads `config('kyc_api.legacy.*')`; fails (exit 1, message) if token hash or secret empty, or a client with that `token_sha256` exists, or name taken; else inserts the row directly (hash as is, secret encrypted, IPs from legacy list, may be empty → prints "add the KYC server IP in the admin page"); prints the client id, never the secret.

- [ ] **Step 1: Write the failing tests:** `test_created_account_records_api_user` (`kyc_api_accounts.kyc_api_client_id === $this->kycClient->id`, audit `new_values.api_user` = name); `test_import_creates_client_that_passes_the_gate` (set legacy config to hash of `$this->kycToken` / `$this->kycSecret` / `[$this->kycIp]`, delete helper's client, run command, signed request → 200); `test_import_refuses_duplicate_token`; `test_import_refuses_missing_env`; `test_import_output_has_no_secret`.
- [ ] **Step 2:** Run the two filters. Expected: FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run `tests/Feature/KycApi`. Expected: all PASS.
- [ ] **Step 5:** Commit `feat(kyc-api): record API user on accounts; import .env credentials`.

### Task 4: Admin page

**Files:**
- Create: `app/Http/Controllers/Admin/KycApiClientController.php`, `resources/views/admin/kyc-api-clients/{index,create,edit}.blade.php`, `resources/views/admin/kyc-api-clients/_secrets.blade.php`
- Modify: `routes/web.php` (super_admin group, after settings routes ~line 95)
- Test: `tests/Feature/KycApi/KycApiClientAdminTest.php`

**Interfaces:** routes named `admin.kyc-api-clients.{index,create,store,edit,update,destroy}` via `Route::resource(...)->except('show')` plus `POST {client}/toggle` `.toggle`, `POST {client}/rotate-token` `.rotate-token`, `POST {client}/rotate-secret` `.rotate-secret`. Secrets reach the view only through `session()->flash('kyc_api_secrets', [...])` read once by `_secrets.blade.php` (copy button, "shown once" warning, KYC `.env` block from `KycApiClientIssuer::envBlock`; a rotate shows only the line that changed). Validation: `name` required max 100 unique; `allowed_ips` textarea, one IP per line or comma, each `FILTER_VALIDATE_IP`, at least one, deduplicated. Destroy refused with an error flash when `accounts()->exists()`. Audit via `AuditService::logAction('kyc_api_client.created|updated|enabled|disabled|token_rotated|secret_rotated|deleted', $client, [name, ips])` — never secret or hash. Index columns: name, IPs, status, last used (time + IP), accounts created, actions; layout follows `resources/views/admin/webhooks/index.blade.php`.

- [ ] **Step 1: Write the failing tests:** `test_admin_role_gets_403`; `test_super_admin_lists_clients`; `test_store_shows_secrets_once` (redirect follows → page contains token; next GET of index does not); `test_store_rejects_invalid_ip_and_empty_list`; `test_rotate_secret_old_secret_fails_at_gate` (then signed call with old secret → 401, with new → 200); `test_rotate_token_old_token_fails_at_gate`; `test_toggle_disables`; `test_destroy_refused_when_accounts_exist`; `test_destroy_unused_client`; `test_audit_rows_contain_no_secrets` (no audit `new_values` JSON contains token, secret or hash).
- [ ] **Step 2:** Run `--filter=KycApiClientAdminTest`. Expected: FAIL.
- [ ] **Step 3:** Implement; remove the `Route::has` guard from Task 2's card.
- [ ] **Step 4:** Run `tests/Feature/KycApi`. Expected: all PASS. Then render-check: index and create pages return 200 for a super admin (already in tests).
- [ ] **Step 5:** Commit `feat(kyc-api): admin page for API users`.

### Task 5: Docs and full suite

**Files:** Modify `docs/kyc-api.md` (setup = admin page + import command for RG; `.env` lines no longer read), `.env.example` (drop `KYC_API_*` or mark "only for one-time import"), `docs/kyc-api-reference.html` (step 2 "Tell rSwitch the IP" → "an rSwitch super admin creates your API user and gives you the three values").

- [ ] **Step 1:** Edit docs.
- [ ] **Step 2:** Run full suite `/opt/homebrew/bin/php vendor/bin/phpunit`. Expected: only the 10 known pre-existing failures (Auth/AuthenticationTest, Auth/RegistrationTest, Admin/UserManagementTest "admin can create user", ExampleTest).
- [ ] **Step 3:** Commit `docs(kyc-api): API users`.

## RG rollout (after merge; needs the user's "deploy")

Copy files as in the 12 Dec deploy (gate on base hashes) → `migrate --force` (new table + nullable column on the small `kyc_api_accounts`) → `config:cache` → **immediately** `php artisan kyc-api:import-env-client "KYC portal"` (until it runs, the API has no API user and answers 503 — it is disabled anyway) → check the admin page.
