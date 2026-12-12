<?php

namespace App\Services\KycApi;

use App\Models\AuditLog;
use App\Models\KycApiAccount;
use App\Models\KycApiClient;
use App\Models\KycProfile;
use App\Models\SipAccount;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\SipProvisioningService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Creates rSwitch clients and SIP accounts for customers approved in the KYC portal.
 *
 * Only ever looks at, changes or lists accounts recorded in kyc_api_accounts (created here).
 * Accounts that existed before the API are never touched; the only thing read from them is
 * "is this number already taken".
 */
class KycProvisioningService
{
    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private KycApiSettings $settings,
        private NumberAllocator $numbers,
        private BalanceService $balance,
        private SipProvisioningService $provisioning,
    ) {}

    /**
     * @param  array  $v  validated CreateKycAccountRequest data
     * @param  string|null  $idempotencyKey  when given, the reply is stored under this key IN THE SAME
     *                                       transaction as the accounts, so a crash after commit can
     *                                       never leave accounts whose passwords nobody can retrieve
     * @return array{account: array{code: string, login: string, password: ?string}, sip_accounts: array<int, array{number: string, secret: string}>}
     *
     * @throws KycApiException
     */
    public function provision(array $v, ?string $idempotencyKey = null): array
    {
        // One approval per customer (NID) at a time: the SIP cap and "reuse the client for a known
        // NID" are read-then-write, and two simultaneous approvals would both pass the check.
        $lock = 'kycapi:nid:' . $v['nid'];
        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS ok', [$lock, (int) config('kyc_api.nid_lock_seconds', 10)]);
        if ((int) ($got->ok ?? 0) !== 1) {
            throw new KycApiException('This customer is being processed, try again shortly.', 409);
        }

        try {
            // Two approvals racing for the same number (or username) lose on the unique index; retry.
            for ($attempt = 1; ; $attempt++) {
                try {
                    [$user, $isNew, $body, $sips] = DB::transaction(function () use ($v, $idempotencyKey) {
                        [$user, $isNew, $password, $sips] = $this->createRecords($v);
                        $body = $this->responseBody($user, $password, $sips);
                        if ($idempotencyKey !== null) {
                            app(IdempotencyGuard::class)->complete($idempotencyKey, 201, $body);
                        }

                        return [$user, $isNew, $body, $sips];
                    });
                    break;
                } catch (UniqueConstraintViolationException $e) {
                    if ($attempt >= self::MAX_ATTEMPTS) {
                        throw new KycApiException('Could not reserve the numbers, please try again.', 409);
                    }
                }
            }
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [$lock]);
        }

        // Committed, reply stored. Nothing below may fail the request.
        $this->pushToSwitch($sips);
        $this->audit('kyc_api.account_created', $user, [
            'reference'  => $v['reference'],
            'numbers'    => array_map(fn (SipAccount $s) => $s->username, $sips),
            'new_client' => $isNew,
            'source'     => $v['source'] ?? null,
            'api_user'   => $this->apiUser()?->name,
        ]);

        return $body;
    }

    /** @param  SipAccount[]  $sips */
    private function responseBody(User $user, ?string $password, array $sips): array
    {
        return [
            'account' => [
                'code'     => (string) $user->id,
                'login'    => (string) $user->username,
                'password' => $password,
            ],
            'sip_accounts' => array_map(fn (SipAccount $s) => [
                'number' => $s->username,
                'secret' => $s->getAttribute('password'),
            ], $sips),
        ];
    }

    /**
     * New SIP password for a number this API created. Anything else (including accounts that
     * existed before the API) is "not found", without saying whether the number exists.
     *
     * @throws KycApiException
     */
    public function resetSipPassword(string $number): string
    {
        $sip = SipAccount::where('username', $number)
            ->whereIn('id', DB::table('kyc_api_sip_accounts')->select('sip_account_id'))
            ->first();

        if ($sip === null) {
            throw new KycApiException('SIP account not found.', 404);
        }

        $secret = Str::password(16, symbols: false);
        $sip->update(['password' => $secret]);

        try {
            // deprovision() = flush the cached directory entry AND drop live registrations, so a
            // phone still registered with the old password stops receiving calls now, not at
            // registration expiry. The account stays active: FreeSWITCH re-reads it on the next
            // REGISTER, which only succeeds with the new password.
            $this->provisioning->deprovision($sip);
        } catch (\Throwable $e) {
            Log::error('kyc_api.provision_failed', ['numbers' => [$number], 'error' => $e->getMessage()]);
        }

        $this->audit('kyc_api.sip_password_reset', $sip->user, ['number' => $number]);

        return $secret;
    }

    /**
     * KYC-created SIP accounts for the KYC portal's Accounts page. No passwords, by design.
     *
     * @return array<int, array{number: string, customer: ?string, login: ?string, account_code: string, last_ip: ?string, source: ?string, created_at: ?string}>
     */
    public function listAccounts(): array
    {
        $sources = KycApiAccount::orderBy('id')->get(['user_id', 'source'])
            ->unique('user_id')->pluck('source', 'user_id');

        return SipAccount::query()
            ->whereIn('id', DB::table('kyc_api_sip_accounts')->select('sip_account_id'))
            ->with('user:id,name,username')
            ->orderByDesc('id')
            ->get(['id', 'user_id', 'username', 'last_registered_ip', 'created_at'])
            ->map(fn (SipAccount $s) => [
                'number'       => $s->username,
                'customer'     => $s->user?->name,
                'login'        => $s->user?->username,
                'account_code' => (string) $s->user_id,
                'last_ip'      => $s->last_registered_ip,
                'source'       => $sources[$s->user_id] ?? null,
                'created_at'   => $s->created_at?->toIso8601String(),
            ])
            ->all();
    }

    /** @return array{0: User, 1: bool, 2: ?string, 3: SipAccount[]} */
    private function createRecords(array $v): array
    {
        if (KycApiAccount::where('reference', $v['reference'])->exists()) {
            throw new KycApiException('Already provisioned. Use reset-password to issue new SIP passwords.', 409);
        }

        $parent = $this->settings->parent();
        if ($parent === null || $this->settings->rateGroupId() === null) {
            throw new KycApiException('KYC API is not available.', 503);
        }

        $channels = $this->settings->channelsPerSip();
        $max = $this->settings->maxSipPerCustomer();
        $requested = array_values($v['numbers']);

        // Existing customer = a client THIS API created for the same NID.
        $userId = KycApiAccount::where('nid', $v['nid'])->orderBy('id')->value('user_id');
        $user = $userId ? User::whereKey($userId)->lockForUpdate()->first() : null;
        if ($user !== null && $user->status !== 'active') {
            throw new KycApiException("This customer's billing account is not active.", 409);
        }

        // Locking read: sees SIPs committed by an approval that finished while we waited.
        $have = $user ? SipAccount::where('user_id', $user->id)->lockForUpdate()->count() : 0;
        if ($have + count($requested) > $max) {
            throw new KycApiException("This customer already has {$have} of {$max} SIP accounts.", 422);
        }

        $chosen = $this->chooseNumbers($requested, $this->settings->sipRanges());

        $password = null;
        $isNew = $user === null;
        if ($isNew) {
            [$user, $password] = $this->createClient($v, $parent, $chosen[0], $channels * count($chosen));
        } else {
            $user->increment('max_channels', $channels * count($chosen));
        }

        $sips = [];
        foreach ($chosen as $number) {
            $sips[] = SipAccount::create([
                'user_id'          => $user->id,
                'username'         => $number,
                'password'         => Str::password(16, symbols: false),
                'auth_type'        => 'password',
                'caller_id_name'   => $number,
                'caller_id_number' => $number,
                'max_channels'     => $channels,
                'codec_allow'      => $this->settings->codecs(),
                'allow_p2p'        => true,
                'status'           => 'active',
            ]);
        }

        $record = KycApiAccount::create([
            'reference' => $v['reference'],
            'user_id'   => $user->id,
            'kyc_api_client_id' => $this->apiUser()?->id,
            'nid'       => $v['nid'],
            'source'    => $v['source'] ?? null,
        ]);
        DB::table('kyc_api_sip_accounts')->insert(array_map(fn (SipAccount $s) => [
            'sip_account_id'     => $s->id,
            'kyc_api_account_id' => $record->id,
            'created_at'         => now(),
        ], $sips));

        return [$user, $isNew, $password, $sips];
    }

    /** Requested numbers in order; a taken one is replaced by the next free one in its range. */
    private function chooseNumbers(array $requested, ?array $ranges): array
    {
        foreach ($requested as $number) {
            if (! $this->numbers->inRanges($number, $ranges)) {
                throw new KycApiException("Number {$number} is outside the allowed range.", 422);
            }
        }

        $chosen = [];
        foreach ($requested as $i => $number) {
            // Keep the requested number unless it is taken, or another requested number already claimed it.
            $claimedByOthers = array_merge($chosen, array_slice($requested, $i + 1));
            if ($this->numbers->isFree($number) && ! in_array($number, $chosen, true)) {
                $chosen[] = $number;
                continue;
            }
            $next = $this->numbers->nextFree($number, $ranges, $claimedByOthers);
            if ($next === null) {
                throw new KycApiException("No free number found after {$number}.", 409);
            }
            $chosen[] = $next;
        }

        return $chosen;
    }

    /** @return array{0: User, 1: string} the client and its plaintext portal password */
    private function createClient(array $v, User $parent, string $firstNumber, int $maxChannels): array
    {
        $reference = $v['reference'];
        $username = User::where('username', $firstNumber)->exists()
            ? 'kyc' . preg_replace('/\D/', '', $reference)
            : $firstNumber;
        $email = ! empty($v['email']) && ! User::where('email', $v['email'])->exists() ? $v['email'] : null;
        $isCompany = ($v['registration_type'] ?? '') === 'company' && ! empty($v['company_name']);
        $password = Str::password(12, symbols: false);

        $user = User::create([
            'name'            => $isCompany ? $v['company_name'] : $v['full_name'],
            'username'        => $username,
            'email'           => $email,
            'contact_email'   => $v['email'] ?? null,
            'phone'           => $v['phone'],
            'address'         => $v['present_address'] ?? null,
            'company_name'    => $v['company_name'] ?? null,
            'password'        => Hash::make($password),
            'role'            => 'client',
            'parent_id'       => $parent->id,
            'status'          => 'active',
            'kyc_status'      => 'approved',
            'kyc_verified_at' => now(),
            'billing_type'    => 'prepaid',
            'balance'         => 0,
            'credit_limit'    => 0,
            'currency'        => ($this->settings->isDirect() ? SystemSetting::get('default_currency') : $parent->currency) ?: 'BDT',
            'rate_group_id'   => $this->settings->rateGroupId(),
            'max_channels'    => $maxChannels,
        ]); // hierarchy_path is set by HasHierarchy on 'created'

        KycProfile::create([
            'user_id'        => $user->id,
            'account_type'   => $isCompany ? 'company' : 'individual',
            'full_name'      => $v['full_name'],
            'contact_person' => $isCompany ? $v['full_name'] : null,
            'phone'          => $v['phone'],
            'address_line1'  => $v['present_address'] ?? '',
            'address_line2'  => $v['permanent_address'] ?? null,
            'city'           => '',
            'postal_code'    => '',
            'country'        => 'BD',
            'id_type'        => 'national_id',
            'id_number'      => $v['nid'],
            'submitted_at'   => now(),
            'reviewed_at'    => now(),
        ]);

        $amount = $this->settings->signupBalance();
        if (bccomp($amount, '0', 4) > 0) {
            $this->balance->credit(
                user: $user,
                amount: $amount,
                type: 'signup_credit',
                referenceType: 'kyc_api',
                description: "KYC signup balance ({$reference})",
                source: 'kyc_api',
            );
        }

        return [$user, $password];
    }

    /** The API user the gate resolved for this request (null outside an API request). */
    private function apiUser(): ?KycApiClient
    {
        $client = request()->attributes->get('kyc_api_client');

        return $client instanceof KycApiClient ? $client : null;
    }

    /**
     * audit_logs.user_id is required and an API call has no logged-in user, so the row is
     * attributed to the client it concerns, with actor=kyc_api. Never throws.
     */
    private function audit(string $action, User $user, array $metadata): void
    {
        try {
            AuditLog::create([
                'user_id'        => $user->id,
                'action'         => $action,
                'auditable_type' => $user->getMorphClass(),
                'auditable_id'   => $user->id,
                'old_values'     => null,
                'new_values'     => ['actor' => 'kyc_api'] + $metadata,
                'ip_address'     => request()->ip() ?? '0.0.0.0',
                'user_agent'     => (string) request()->userAgent(),
                'created_at'     => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('kyc_api.audit_failed', ['action' => $action, 'user_id' => $user->id, 'error' => $e->getMessage()]);
        }
    }

    /** FreeSWITCH reads accounts at registration time anyway; a failure here never fails the approval. */
    private function pushToSwitch(array $sips): void
    {
        try {
            foreach ($sips as $sip) {
                $this->provisioning->provision($sip, skipReload: true);
            }
            $this->provisioning->reloadSwitch();
        } catch (\Throwable $e) {
            Log::error('kyc_api.provision_failed', [
                'numbers' => array_map(fn (SipAccount $s) => $s->username, $sips),
                'error'   => $e->getMessage(),
            ]);
        }
    }
}
