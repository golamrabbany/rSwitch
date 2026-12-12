# KYC Provisioning API Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A signed, IP-locked, idempotent API under `/api/kyc/*` that lets the RG KYC portal create a client + SIP accounts on approval, check/find free numbers, list its accounts and reset a SIP password.

**Architecture:** One middleware (`kyc.api`) does every security check. Business rules come from `SystemSetting` keys `kyc_api.*` (edited on the existing System Settings page); secrets come from `.env` via `config/kyc_api.php`. Three small services (`KycApiSettings`, `NumberAllocator`, `IdempotencyGuard`) feed one `KycProvisioningService`; thin controllers in `App\Http\Controllers\Api\Kyc`.

**Tech Stack:** Laravel 12, PHP 8.4, MySQL 8.4, PHPUnit feature tests with `RefreshDatabase`.

**Spec:** `docs/superpowers/specs/2026-12-12-kyc-provisioning-api-design.md` (read it first). The client it must match: `/Users/mgrnahid/projects/TexSot/KYC/RG-KYC/app/Services/Billing/BillingClient.php`.

## Global Constraints

- Tests: `./vendor/bin/sail test --filter=<Name>`; if Sail is down use `/opt/homebrew/bin/php vendor/bin/phpunit --filter=<Name>` (MAMP `php` is too old).
- Signature (must equal KYC's `BillingClient::signature()`): `hash_hmac('sha256', strtoupper(METHOD)."\n".PATH_AND_QUERY."\n".TIMESTAMP."\n".RAW_BODY, secret)`, PATH_AND_QUERY = `$request->getRequestUri()`, RAW_BODY = `$request->getContent()`. Known vector: method `POST`, path `/api/kyc/accounts`, ts `1700000000`, body `{"a":1}`, secret `test-secret` → `c7473ab211922c65aec16d3659ccf400487045c84c3fbd680aea9b6297a7129a`.
- Timestamp window ±300 s; replay cache TTL 600 s; idempotency replay 24 h; in-progress row stale after 10 min; `next` search cap 10,000.
- Every rejection by the middleware after the IP check answers `401 {"message":"Unauthorized."}`; IP failure `403 {"message":"Forbidden."}`; not ready `503 {"message":"KYC API is not available."}`. Log the reason (`Log::warning('kyc_api.rejected', ['reason'=>…, 'ip'=>…])`), never the token, secret, signature or body.
- Never return or log a password/secret except in the create and reset responses. Never write passwords to `audit_logs`.
- **Never modify or expose pre-existing clients/SIP accounts.** "Customer" lookup, list and reset only see users in `kyc_api_accounts`. The only read of other data is "is this number taken".
- New-client defaults: `role=client`, `status=active`, `kyc_status=approved`, `billing_type=prepaid`, `balance=0`, `credit_limit=0`, `country=BD`, `id_type=national_id`.
- Setting defaults: `kyc_api.enabled`=0, `kyc_api.parent_id`='', `kyc_api.rate_group_id`='', `kyc_api.channels_per_sip`=2, `kyc_api.max_sip_per_customer`=5, `kyc_api.signup_balance`=0, `kyc_api.codecs`=`ulaw,alaw,g729`.
- Commit after each task with the `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>` trailer. Do not push.

## Review Focus

1. **Numbers sent as JSON integers** (`9603123456` instead of `"09603123456"`) lose the leading zero → must be `422`, never silently provisioned. Test in Task 5.
2. **A requested number already held by a pre-existing (non-KYC) SIP account** → a substitute is given and the old SIP row is byte-for-byte unchanged. Test in Task 5.
3. **KYC email already used by another rSwitch user** → new client gets `email = NULL`, the other user untouched. Test in Task 5.
4. **Bangla text in the body, unescaped UTF-8** (`JSON_UNESCAPED_UNICODE`) → signature still verifies (raw bytes are signed). Test in Task 2.
5. **Timestamp in the future beyond 300 s, or non-numeric** → 401. Test in Task 2.

---

### Task 1: Settings, config and credentials command

**Files:**
- Create: `config/kyc_api.php`, `app/Services/KycApi/KycApiSettings.php`, `app/Console/Commands/KycApiCredentials.php`, `resources/views/admin/settings/_kyc-api.blade.php`
- Modify: `app/Models/SystemSetting.php` (`seedDefaults()` — add 7 rows, `group` = `kyc_api`), `app/Http/Controllers/Admin/SystemSettingController.php` (`$groupOrder` append `kyc_api`; validate `kyc_api.*` in `update()`), `resources/views/admin/settings/index.blade.php` (include partial for `kyc_api` group like `payment_gateways`; title "KYC API"), `.env.example`
- Test: `tests/Feature/KycApi/KycApiSettingsTest.php`

**Interfaces:**
- Produces: `config('kyc_api.token_sha256'|'signing_secret'|'allowed_ips')` (allowed_ips = array, parsed from comma list, trimmed, empties dropped); `KycApiSettings` (resolve with `app()`):
  `isReady(): bool` (secrets + IPs set, enabled, parent is an active reseller, rate group exists), `allowedIps(): array`, `tokenSha256(): ?string`, `signingSecret(): ?string`, `parent(): ?User`, `rateGroupId(): ?int`, `channelsPerSip(): int`, `maxSipPerCustomer(): int`, `signupBalance(): string` (bcmath string, 4 dp), `codecs(): string`.
- Setting keys use dots: `kyc_api.enabled` etc. `SystemSetting::get` caches 300 s; `update()` already forgets the cache key.

- [ ] **Step 1: Write failing tests** — `test_not_ready_by_default` (fresh seed → `isReady()` false); `test_ready_when_secrets_ips_enabled_parent_and_rate_group_set` (config set via `config([...])`, settings set via `SystemSetting::set`, reseller factory `status=active` → true); `test_not_ready_when_parent_is_not_a_reseller` (client user id → false); `test_not_ready_when_parent_reseller_suspended`; `test_defaults` (`channelsPerSip()===2`, `maxSipPerCustomer()===5`, `signupBalance()==='0.0000'`, `codecs()==='ulaw,alaw,g729'`); `test_settings_update_rejects_unknown_rate_group` and `test_settings_update_rejects_non_reseller_parent` (super_admin `PUT /admin/settings` → session errors, value unchanged); `test_settings_update_rejects_channels_out_of_range` (0 and 31 rejected; 1..30 allowed); `test_credentials_command_prints_token_secret_and_hash` (`artisan kyc-api:credentials` output contains `KYC_API_TOKEN_SHA256=` + 64 hex, `BILLING_API_TOKEN=` + 48 chars, `KYC_API_SIGNING_SECRET=`/`BILLING_API_SIGNING_SECRET=` same 64-char value, and `hash('sha256', token)` matches).
- [ ] **Step 2: Run** `./vendor/bin/sail test --filter=KycApiSettingsTest` → FAIL (class not found).
- [ ] **Step 3: Implement.** Seed rows: types `boolean`/`integer`/`integer`/`integer`/`integer`/`float`/`string`, labels "Enable KYC API", "Reseller for KYC clients", "Rate group", "Channels per SIP account", "Max SIP accounts per customer", "Signup balance", "Codecs". Validation in `update()` only when keys present: `parent_id` nullable exists users,id with role reseller; `rate_group_id` nullable exists rate_groups,id; `channels_per_sip` integer 1–30; `max_sip_per_customer` integer 1–50; `signup_balance` numeric 0–100000; `codecs` regex `^[a-z0-9]+(,[a-z0-9]+)*$`. Partial: reseller `<select>` (active resellers), rate group `<select>`, number inputs, enabled toggle, and a read-only line showing whether `.env` secrets/IPs are set (never their values). Credentials command: `Str::random(48)` token, `bin2hex(random_bytes(32))` secret; prints two labelled blocks ("rSwitch .env", "KYC .env").
- [ ] **Step 4: Run** the filter → PASS; also `--filter=SystemSetting` → PASS (existing tests).
- [ ] **Step 5: Commit** `feat(kyc-api): settings, config and credentials command`.

### Task 2: `kyc.api` middleware and test signing helper

**Files:**
- Create: `app/Http/Middleware/VerifyKycApiRequest.php`, `tests/Concerns/SignsKycApiRequests.php`
- Modify: `bootstrap/app.php` (alias `'kyc.api' => VerifyKycApiRequest::class`), `app/Providers/AppServiceProvider.php` (`RateLimiter::for('kyc-api', fn ($r) => Limit::perMinute(60)->by($r->ip()))`)
- Test: `tests/Feature/KycApi/KycApiMiddlewareTest.php`

**Interfaces:**
- Consumes: `KycApiSettings` (Task 1).
- Produces: middleware alias `kyc.api`; trait `SignsKycApiRequests` with `configureKycApi(array $overrides = []): User` (sets config + settings to ready, returns the parent reseller; IP `10.9.9.9`, token `test-token`, secret `test-secret`) and `kycCall(string $method, string $uri, ?array $payload = null, array $headers = [], ?int $timestamp = null, int $jsonFlags = 0): TestResponse` (raw body = `$payload === null ? '' : json_encode($payload, $jsonFlags)`, signs with the Global-Constraints formula, sends `REMOTE_ADDR=10.9.9.9`, `Authorization: Bearer test-token`, `Content-Type: application/json`, `Accept: application/json`; `$headers` override any of them).
- Checks in order (spec §Security): ready → IP → token (`hash_equals(sha256)`) → timestamp (`ctype_digit`, |now−ts| ≤ 300) → signature (`hash_equals`) → replay (`Cache::add('kycapi:sig:'.$sig, 1, 600)`).

- [ ] **Step 1: Write failing tests** against a test-only route registered in `setUp()`: `Route::middleware(['kyc.api'])->match(['GET','POST'], '/api/kyc/_probe', fn () => response()->json(['ok' => true]))`. Tests: `test_known_vector_matches_kyc_formula` (assert helper's signature for the Global-Constraints vector equals `c7473ab2…129a`); `test_valid_get_with_query_passes` (`/api/kyc/_probe?from=0960` → 200); `test_valid_post_passes`; `test_unescaped_bangla_body_passes` (`['full_name' => 'মোঃ রহিম']`, `JSON_UNESCAPED_UNICODE`); `test_503_when_not_ready`; `test_403_from_other_ip`; `test_401_wrong_token`; `test_401_missing_signature`; `test_401_tampered_body` (sign one body, send another); `test_401_timestamp_too_old` (now−301); `test_401_timestamp_in_future` (now+301); `test_401_non_numeric_timestamp`; `test_401_replayed_request` (same ts + body twice → 200 then 401); every 401 body is exactly `{"message":"Unauthorized."}`.
- [ ] **Step 2: Run** `--filter=KycApiMiddlewareTest` → FAIL.
- [ ] **Step 3: Implement** `VerifyKycApiRequest::handle(Request $request, Closure $next): Response`.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(kyc-api): signed, IP-locked request middleware`.

### Task 3: Number allocator and number endpoints

**Files:**
- Create: `app/Services/KycApi/NumberAllocator.php`, `app/Http/Controllers/Api/Kyc/NumberController.php`
- Modify: `routes/api.php` — group `Route::prefix('kyc')->middleware(['kyc.api', 'throttle:kyc-api'])`; `GET numbers/next` **before** `GET numbers/{number}`; `{number}` `->where('number', '[0-9]{6,20}')`
- Test: `tests/Feature/KycApi/KycNumbersTest.php`

**Interfaces:**
- Produces: `NumberAllocator::isFree(string $number): bool` (no `sip_accounts.username` equal); `inRanges(string $number, ?array $ranges): bool` (null/empty ranges → true; same `strcmp` start/end rule as `Reseller/SipAccountController.php:119-130`); `nextFree(string $from, ?array $ranges = null, array $exclude = []): ?string` — walks upward keeping width (`str_pad(..., STR_PAD_LEFT, '0')`), skips `$exclude`, stops when leaving the containing range or after 10,000 steps → null. Check candidates in batches of 500 with one `whereIn` query per batch.
- Routes: `GET /api/kyc/numbers/{number}` → `{"number": "...", "free": bool}`; `GET /api/kyc/numbers/next?from=` (`from` required `^[0-9]{6,20}$`, else 422) → `{"number": "..."}` or `404 {"message":"No free number found after {from}."}`. `next` uses the parent reseller's `sip_ranges`.

- [ ] **Step 1: Write failing tests** (use `SignsKycApiRequests`): `test_free_number` (`09603000001` → free true); `test_taken_number` (SIP factory username `09603000001` → false); `test_next_skips_taken_and_keeps_leading_zero` (taken `09603000001`,`09603000002` → `09603000003`); `test_next_returns_from_itself_when_free`; `test_next_respects_reseller_range` (parent `sip_ranges=[['start'=>'09603000001','end'=>'09603000002']]`, both taken → 404); `test_next_404_after_cap` (unit test on `NumberAllocator` with a mocked/partial `isFree` or 10,001 seeded rows — prefer a protected `$cap` property set to 5 in the test); `test_number_route_rejects_letters` (`/api/kyc/numbers/abc123` → 404); `test_next_requires_from` (422).
- [ ] **Step 2: Run** `--filter=KycNumbersTest` → FAIL.
- [ ] **Step 3: Implement** allocator + controller.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(kyc-api): number availability endpoints`.

### Task 4: Tables, models and idempotency guard

**Files:**
- Create migrations: `2026_12_12_000001_create_kyc_api_accounts_table.php` (`id`, `reference` string(40) unique, `user_id` FK users cascade, `nid` string(20) index, `source` string(150) nullable, timestamps); `2026_12_12_000002_create_kyc_api_idempotency_table.php` (`key` string(100) primary, `request_hash` char(64), `status_code` smallint nullable, `response` longText nullable, `created_at` timestamp, `completed_at` timestamp nullable); `2026_12_12_000003_add_signup_credit_to_transactions_type.php` (same `MODIFY COLUMN type ENUM(...)` list as `2026_07_21_000001` **plus `'signup_credit'` appended last**; `down()` restores that list)
- Create: `app/Models/KycApiAccount.php` (`belongsTo user`), `app/Models/KycApiIdempotency.php` (string PK `key`, no `updated_at`, `MassPrunable` → `where('created_at','<',now()->subDay())`), `app/Services/KycApi/IdempotencyGuard.php`, `app/Services/KycApi/IdempotencyResult.php`
- Modify: `routes/console.php` → `Schedule::command('model:prune', ['--model' => [\App\Models\KycApiIdempotency::class]])->dailyAt('03:30');`
- Test: `tests/Feature/KycApi/IdempotencyGuardTest.php`

**Interfaces:**
- Produces: `IdempotencyGuard::begin(string $key, string $requestHash): IdempotencyResult`; `complete(string $key, int $status, array $body): void` (stores `Crypt::encryptString(json_encode($body))`, sets `completed_at`); `abandon(string $key): void` (deletes row).
  `IdempotencyResult` readonly: `string $action` (`'proceed'|'replay'|'conflict'`), `?int $status`, `?array $body`, `?string $message`.
- Rules (spec §Idempotency): insert first; duplicate key → load: different hash → conflict "Idempotency-Key reused with a different request."; completed and `created_at` within 24 h → replay; in progress and started < 10 min ago → conflict "Already in progress, try again shortly."; otherwise (stale in-progress or older than 24 h) delete and insert → proceed.

- [ ] **Step 1: Write failing tests:** `test_first_call_proceeds`; `test_completed_key_replays_identical_body`; `test_stored_response_is_encrypted` (raw DB `response` column does not contain the password string); `test_same_key_different_hash_conflicts`; `test_in_progress_conflicts`; `test_stale_in_progress_proceeds` (travel 11 min); `test_expired_completed_proceeds` (travel 25 h); `test_abandon_allows_retry`; `test_prune_removes_rows_older_than_a_day` (`artisan model:prune --model=...`); `test_signup_credit_type_accepted` (create a `Transaction` with `type='signup_credit'`).
- [ ] **Step 2: Run** `--filter=IdempotencyGuardTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS. Run `--filter=Transaction` and `--filter=Balance` → still PASS.
- [ ] **Step 5: Commit** `feat(kyc-api): idempotency store, account map, signup_credit type`.

### Task 5: Provisioning service and `POST /api/kyc/accounts`

**Files:**
- Create: `app/Services/KycApi/KycProvisioningService.php`, `app/Services/KycApi/KycApiException.php` (`__construct(string $message, public readonly int $status)`), `app/Http/Requests/Api/Kyc/CreateKycAccountRequest.php`, `app/Http/Controllers/Api/Kyc/AccountController.php` (`store`)
- Modify: `routes/api.php` (`POST accounts`)
- Test: `tests/Feature/KycApi/KycCreateAccountTest.php`

**Interfaces:**
- Consumes: `KycApiSettings`, `NumberAllocator`, `IdempotencyGuard`, `BalanceService::credit(User $user, string $amount, string $type, ?string $referenceType, ?int $referenceId, string $description, ?int $createdBy, ?string $source, ?string $remarks)`, `SipProvisioningService::provision(SipAccount $sip, bool $skipReload = false)` + `reloadSwitch()`, `AuditService::logAction(string $action, ?Model $model, ?array $metadata)`.
- Produces: `KycProvisioningService::provision(array $validated): array` → `['account' => ['code' => (string) $user->id, 'login' => $user->username, 'password' => ?string], 'sip_accounts' => [['number' => '…', 'secret' => '…'], …]]` in request order; throws `KycApiException`.
- Validation (`CreateKycAccountRequest`): `reference` required `^kyc-[0-9]{1,12}$`; `nid` required **string** `^[0-9]{10,17}$`; `full_name` required string max 150; `phone` required string max 20; `email` nullable email max 255; `present_address`, `permanent_address` nullable string max 255; `registration_type` nullable string max 30; `company_name` nullable string max 150; `account_limit` nullable integer (ignored); `numbers` required array 1–20, `distinct`; `numbers.*` required **string** `^[0-9]{6,20}$`; `source` nullable string max 150. Header `Idempotency-Key` required, max 100 → else `400 {"message":"Idempotency-Key header is required."}`. Validation errors use Laravel's normal 422 JSON (has `message`).
- Controller flow: header check → `begin(key, hash('sha256', $request->getContent()))` → replay/conflict(409) → validate → `provision()` → `complete(key, 201, body)` → 201. On any exception: `abandon(key)`; `KycApiException` → `{message}` with its status; anything else → log + `500 {"message":"Could not create the account. Please try again."}`.
- Service algorithm (one `DB::transaction`, retried up to 3 times on duplicate-key `QueryException` code 23000 for `sip_accounts.username`/`users.username`):
  1. `KycApiAccount::where('reference')->exists()` → 409 "Already provisioned. Use reset-password to issue new SIP passwords."
  2. Customer = user of the first `KycApiAccount` with this `nid` (`lockForUpdate` on the user) or null.
  3. Cap: `existingSipCount + count(numbers) > maxSipPerCustomer()` → 422 "This customer already has {n} of {max} SIP accounts." (new customer: n = 0).
  4. Numbers: for each requested number: not `inRanges(parent ranges)` → 422 "Number {x} is outside the allowed range."; if `isFree` and not already chosen → keep; else `nextFree($x, $ranges, $chosen)` ?? 409 "No free number found after {x}.".
  5. New customer: create `User` per spec table (`username` = first chosen number unless `users.username` taken → `'kyc'.<digits of reference>`; `email` = payload email unless another user has it → null; `contact_email` = payload email; `password` = `Hash::make(Str::password(12, symbols: false))`; `currency` = parent currency ?: `BDT`; `max_channels` = channelsPerSip × count); `KycProfile` per spec; if `signupBalance() > 0` → `credit($user, $amount, 'signup_credit', 'kyc_api', null, "KYC signup balance ({$reference})", null, 'kyc_api', null)`. Existing customer: `increment('max_channels', channelsPerSip × count)`.
  6. SIPs: `Str::password(16, symbols: false)`, `auth_type=password`, caller id name/number = number, `max_channels` = channelsPerSip, `codec_allow` = codecs, `allow_p2p=true`, `status=active`.
  7. `KycApiAccount::create([reference, user_id, nid, source])`.
  After commit: `provision($sip, skipReload: true)` each, then `reloadSwitch()`, inside try/catch → `Log::error('kyc_api.provision_failed', …)`, never rethrown. Then `AuditService::logAction('kyc_api.account_created', $user, ['reference'=>…, 'numbers'=>…, 'new_client'=>bool, 'source'=>…])`.

- [ ] **Step 1: Write failing tests** (settings ready, `SipProvisioningService` mocked with `$this->mock(...)` expecting `provision` ×N and `reloadSwitch` ×1):
  `test_creates_client_profile_and_sips` (201; user role client, parent = configured reseller, rate group, `kyc_status=approved`, `max_channels`=4 for 2 numbers; profile `id_type=national_id`, `id_number`=nid; SIPs `max_channels`=2, codecs; response passwords verify: `Hash::check(account.password, user.password)` and SIP secret equals stored SIP password);
  `test_signup_balance_credited_once` (setting 50 → balance `50.0000`, one `signup_credit` transaction; then a second registration same NID → still one transaction);
  `test_known_nid_adds_sips_to_same_client` (second reference, same nid → same `account.code`, `password` null, `max_channels` 6);
  `test_cap_of_five` (4 existing + 2 requested → 422 "This customer already has 4 of 5 SIP accounts.", nothing created, idempotency row gone);
  `test_preexisting_client_with_same_nid_untouched` (factory client + `KycProfile` with that nid → new client created; old user's `updated_at`, `max_channels`, SIP rows unchanged);
  `test_taken_number_gets_substitute_and_old_sip_unchanged` (pre-existing SIP `09603000001` → response number `09603000002`; old row's attributes identical before/after);
  `test_email_in_use_gives_null_email`;
  `test_numbers_as_integers_rejected` (`'numbers' => [9603000001]` → 422);
  `test_replay_returns_identical_body` (same key + same body twice → identical JSON, one user created);
  `test_same_key_different_body_409`;
  `test_reference_already_provisioned_409` (idempotency row deleted manually, retry → 409);
  `test_missing_idempotency_key_400`;
  `test_out_of_range_number_422` (parent `sip_ranges` set);
  `test_provision_failure_still_201` (mock `provision` throws → 201, rows exist);
  `test_audit_has_no_secrets` (latest `audit_logs` row JSON does not contain any returned password).
- [ ] **Step 2: Run** `--filter=KycCreateAccountTest` → FAIL.
- [ ] **Step 3: Implement** request, exception, service, controller, route.
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(kyc-api): create client and SIP accounts on KYC approval`.

### Task 6: List accounts and reset SIP password

**Files:**
- Create: `app/Http/Controllers/Api/Kyc/SipPasswordController.php`
- Modify: `app/Http/Controllers/Api/Kyc/AccountController.php` (`index`), `app/Services/KycApi/KycProvisioningService.php` (add `resetSipPassword`), `routes/api.php` (`GET accounts`, `POST sip-accounts/{number}/reset-password` with the same `where`)
- Test: `tests/Feature/KycApi/KycAccountsListAndResetTest.php`

**Interfaces:**
- Produces: `KycProvisioningService::resetSipPassword(string $number): string` (throws `KycApiException('SIP account not found.', 404)` unless the SIP's `user_id` is in `kyc_api_accounts`); saves `Str::password(16, symbols: false)`, `provision($sip)` (with reload) in try/catch-log, audit `kyc_api.sip_password_reset` with `['number'=>…]`.
- `GET /api/kyc/accounts` → `{"data":[{number, customer, login, account_code, last_ip, source, created_at}]}`, newest SIP first; `source` from the user's earliest `KycApiAccount`; `created_at` ISO-8601.
- `POST /api/kyc/sip-accounts/{number}/reset-password` → `{"number":"…","secret":"…"}`.

- [ ] **Step 1: Write failing tests:** `test_list_only_kyc_created` (one KYC client with 2 SIPs + one unrelated SIP → 2 rows); `test_list_never_contains_secrets` (response JSON has no `password`/`secret` key and no stored SIP password value); `test_reset_changes_password_and_returns_it`; `test_reset_404_for_non_kyc_sip` (pre-existing SIP → 404, password unchanged); `test_reset_404_for_unknown_number`.
- [ ] **Step 2: Run** `--filter=KycAccountsListAndResetTest` → FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** → PASS.
- [ ] **Step 5: Commit** `feat(kyc-api): account list and SIP password reset`.

### Task 7: End-to-end check against the real KYC client, deploy notes

**Files:**
- Create: `docs/kyc-api.md` (for operators: endpoints table, how to run `kyc-api:credentials`, which values go in which `.env`, settings page location, the Cloudflare real-IP check from the spec, nginx HTTPS-only, how to switch off: setting `kyc_api.enabled`=0)
- Modify: `CLAUDE.md` (one row in "Key Services": `KycProvisioningService` — KYC portal provisioning API at `/api/kyc/*`)

- [ ] **Step 1: Cross-check with the real client.** In the KYC repo (`/Users/mgrnahid/projects/TexSot/KYC/RG-KYC`) run its existing `tests/Feature/BillingClientTest.php` to confirm it is green, then from rSwitch start `./vendor/bin/sail up -d`, configure ready settings + `.env` values (allowed IP = the Docker host gateway as seen by Laravel), point a scratch KYC `.env` at `http://localhost/api`, and run in KYC `php artisan tinker`: `app(\App\Services\Billing\BillingClient::class)->isNumberFree('09603999999')` → `true`; `nextFreeNumber('09603999999')` → `"09603999999"`; `createAccount($registration, ['09603999999'])` against a factory/registration row → returns `account_code`, one SIP with a secret; repeat the same call → identical result; `listAccounts()` → one row, no password field; `resetSipPassword('09603999999')` → new string. Expected: all succeed with no `BillingException`.
- [ ] **Step 2: Run the whole suite** `./vendor/bin/sail test` → no new failures versus `master` (note pre-existing failures, if any, in the commit message).
- [ ] **Step 3: Write `docs/kyc-api.md`** and the CLAUDE.md row.
- [ ] **Step 4: Commit** `docs(kyc-api): operator notes`.
