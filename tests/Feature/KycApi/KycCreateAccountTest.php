<?php

namespace Tests\Feature\KycApi;

use App\Models\AuditLog;
use App\Models\KycApiAccount;
use App\Models\KycProfile;
use App\Models\SipAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\SipProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Mockery\MockInterface;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycCreateAccountTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    private User $parent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parent = $this->configureKycApi();
        $this->mock(SipProvisioningService::class, function (MockInterface $m) {
            $m->shouldReceive('provision')->andReturnNull();
            $m->shouldReceive('reloadSwitch')->andReturnNull();
        });
    }

    private function payload(int $id = 1, array $numbers = ['09603000001', '09603000002'], array $over = []): array
    {
        return array_merge([
            'reference'         => "kyc-{$id}",
            'nid'               => '1990123456789',
            'full_name'         => 'Rahim Uddin',
            'phone'             => '01711000000',
            'email'             => 'rahim@example.com',
            'present_address'   => 'House 1, Dhaka',
            'permanent_address' => 'Village 2, Comilla',
            'registration_type' => 'individual',
            'company_name'      => null,
            'account_limit'     => count($numbers),
            'numbers'           => $numbers,
            'source'            => 'Self sign-up',
        ], $over);
    }


    /** Each call is signed with its own timestamp, as KYC does for a manual retry (same second = replay = 401). */
    private function create(array $payload, ?string $key = null)
    {
        $key ??= 'kyc-registration-' . substr($payload['reference'], 4);

        return $this->kycCall('POST', '/api/kyc/accounts', $payload, ['Idempotency-Key' => $key]);
    }

    public function test_creates_client_profile_and_sips(): void
    {
        $r = $this->create($this->payload())->assertCreated();

        $user = User::findOrFail((int) $r->json('account.code'));
        $this->assertSame('client', $user->role);
        $this->assertSame($this->parent->id, $user->parent_id);
        $this->assertSame((int) \App\Models\SystemSetting::get('kyc_api_rate_group_id'), $user->rate_group_id);
        $this->assertSame('approved', $user->kyc_status);
        $this->assertSame('active', $user->status);
        $this->assertSame('prepaid', $user->billing_type);
        $this->assertSame(4, (int) $user->max_channels);
        $this->assertSame('09603000001', $r->json('account.login'));
        $this->assertSame('09603000001', $user->username);
        $this->assertTrue(Hash::check($r->json('account.password'), $user->password));

        $profile = KycProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('national_id', $profile->id_type);
        $this->assertSame('1990123456789', $profile->id_number);
        $this->assertSame('BD', $profile->country);

        $this->assertSame(['09603000001', '09603000002'], array_column($r->json('sip_accounts'), 'number'));
        foreach ($r->json('sip_accounts') as $s) {
            $sip = SipAccount::where('username', $s['number'])->firstOrFail();
            $this->assertSame($user->id, $sip->user_id);
            $this->assertSame(2, (int) $sip->max_channels);
            $this->assertSame('ulaw,alaw,g729', $sip->codec_allow);
            $this->assertSame($s['secret'], $sip->password);
            $this->assertSame(16, strlen($s['secret']));
        }
    }

    public function test_signup_balance_credited_once(): void
    {
        \App\Models\SystemSetting::set('kyc_api_signup_balance', '50');
        $code = $this->create($this->payload(1, ['09603000001']))->assertCreated()->json('account.code');
        $this->create($this->payload(2, ['09603000002']))->assertCreated();

        $this->assertSame('50.0000', (string) User::find($code)->balance);
        $this->assertSame(1, Transaction::where('user_id', $code)->where('type', 'signup_credit')->count());
    }

    public function test_no_signup_transaction_when_balance_zero(): void
    {
        $code = $this->create($this->payload(1, ['09603000001']))->assertCreated()->json('account.code');
        $this->assertSame(0, Transaction::where('user_id', $code)->count());
    }

    public function test_known_nid_adds_sips_to_same_client(): void
    {
        $first = $this->create($this->payload(1))->assertCreated();
        $second = $this->create($this->payload(2, ['09603000003']))->assertCreated();

        $this->assertSame($first->json('account.code'), $second->json('account.code'));
        $this->assertNull($second->json('account.password'));
        $this->assertSame(6, (int) User::find($first->json('account.code'))->max_channels);
        $this->assertSame(1, User::where('role', 'client')->count());
    }

    public function test_cap_of_five(): void
    {
        $this->create($this->payload(1, ['09603000001', '09603000002', '09603000003', '09603000004']))->assertCreated();

        $this->create($this->payload(2, ['09603000005', '09603000006']))
            ->assertStatus(422)
            ->assertExactJson(['message' => 'This customer already has 4 of 5 SIP accounts.']);

        $this->assertSame(4, SipAccount::count());
        $this->assertDatabaseMissing('kyc_api_idempotency', ['key' => 'kyc-registration-2']);
        $this->assertDatabaseMissing('kyc_api_accounts', ['reference' => 'kyc-2']);
    }

    public function test_preexisting_client_with_same_nid_untouched(): void
    {
        $old = User::factory()->client()->create(['parent_id' => $this->parent->id, 'max_channels' => 3]);
        KycProfile::factory()->create(['user_id' => $old->id, 'id_type' => 'national_id', 'id_number' => '1990123456789']);
        $oldSip = SipAccount::factory()->create(['user_id' => $old->id, 'username' => '09603999999']);
        $before = [$old->fresh()->getAttributes(), $oldSip->fresh()->getAttributes()];

        $r = $this->create($this->payload())->assertCreated();

        $this->assertNotSame((string) $old->id, $r->json('account.code'));
        $this->assertSame($before, [$old->fresh()->getAttributes(), $oldSip->fresh()->getAttributes()]);
    }

    public function test_taken_number_gets_substitute_and_old_sip_unchanged(): void
    {
        $old = SipAccount::factory()->create(['username' => '09603000001']);
        $before = $old->fresh()->getAttributes();

        $r = $this->create($this->payload(1, ['09603000001']))->assertCreated();

        $this->assertSame('09603000002', $r->json('sip_accounts.0.number'));
        $this->assertSame($before, $old->fresh()->getAttributes());
    }

    public function test_substitute_never_duplicates_a_requested_number(): void
    {
        SipAccount::factory()->create(['username' => '09603000001']);

        $r = $this->create($this->payload(1, ['09603000001', '09603000002']))->assertCreated();

        // KYC maps answers to requests by position: requested 01 (taken) -> 03, requested 02 -> 02.
        $this->assertSame(['09603000003', '09603000002'], array_column($r->json('sip_accounts'), 'number'));
    }

    public function test_email_in_use_gives_null_email(): void
    {
        $other = User::factory()->create(['email' => 'rahim@example.com']);
        $before = $other->fresh()->getAttributes();

        $code = $this->create($this->payload())->assertCreated()->json('account.code');

        $this->assertNull(User::find($code)->email);
        $this->assertSame('rahim@example.com', User::find($code)->contact_email);
        $this->assertSame($before, $other->fresh()->getAttributes());
    }

    public function test_username_falls_back_when_taken(): void
    {
        User::factory()->create(['username' => '09603000001']);

        $r = $this->create($this->payload(7, ['09603000001']))->assertCreated();

        $this->assertSame('kyc7', $r->json('account.login'));
    }

    public function test_numbers_as_integers_rejected(): void
    {
        $this->create($this->payload(1, [9603000001]))->assertStatus(422);
        $this->assertSame(0, SipAccount::count());
    }

    public function test_invalid_nid_rejected(): void
    {
        $this->create($this->payload(1, ['09603000001'], ['nid' => '12-34']))->assertStatus(422);
    }

    public function test_replay_returns_identical_body(): void
    {
        $p = $this->payload();
        $first = $this->create($p)->assertCreated();
        $second = $this->create($p)->assertCreated();

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, User::where('role', 'client')->count());
        $this->assertSame(2, SipAccount::count());
    }

    public function test_same_key_different_body_409(): void
    {
        $this->create($this->payload(1, ['09603000001']))->assertCreated();

        $this->create($this->payload(1, ['09603000005']), 'kyc-registration-1')
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Idempotency-Key reused with a different request.']);
    }

    public function test_reference_already_provisioned_409(): void
    {
        $p = $this->payload();
        $this->create($p)->assertCreated();
        DB::table('kyc_api_idempotency')->delete();

        $this->create($p)
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Already provisioned. Use reset-password to issue new SIP passwords.']);
        $this->assertSame(2, SipAccount::count());
    }

    public function test_missing_idempotency_key_400(): void
    {
        $this->kycCall('POST', '/api/kyc/accounts', $this->payload())
            ->assertStatus(400)
            ->assertExactJson(['message' => 'Idempotency-Key header is required.']);
    }

    public function test_out_of_range_number_422(): void
    {
        $this->parent->update(['sip_ranges' => [['start' => '09603000001', 'end' => '09603000099']]]);

        $this->create($this->payload(1, ['09604000001']))
            ->assertStatus(422)
            ->assertExactJson(['message' => 'Number 09604000001 is outside the allowed range.']);
    }

    public function test_no_reseller_creates_direct_client_under_super_admin(): void
    {
        $sa = User::factory()->create(['role' => 'super_admin', 'status' => 'active']);
        \App\Models\SystemSetting::set('kyc_api_parent_id', '');
        \App\Models\SystemSetting::set('default_currency', 'BDT');
        $sa->update(['currency' => 'USD']); // the super admin's own currency is not used

        $this->create($this->payload(1, ['09611000001']))->assertCreated();

        $client = User::where('username', '09611000001')->sole();
        $this->assertSame($sa->id, $client->parent_id);
        $this->assertSame("/{$sa->id}/{$client->id}/", $client->hierarchy_path);
        $this->assertSame('client', $client->role);
        $this->assertSame('BDT', $client->currency);
    }

    public function test_provision_failure_still_201(): void
    {
        $this->mock(SipProvisioningService::class, function (MockInterface $m) {
            $m->shouldReceive('provision')->andThrow(new \RuntimeException('ESL down'));
            $m->shouldReceive('reloadSwitch')->andReturnNull();
        });

        $this->create($this->payload())->assertCreated();
        $this->assertSame(2, SipAccount::count());
    }

    public function test_provisions_each_sip_then_reloads_once(): void
    {
        $this->mock(SipProvisioningService::class, function (MockInterface $m) {
            $m->shouldReceive('provision')->twice()->withArgs(fn ($sip, $skip) => $skip === true);
            $m->shouldReceive('reloadSwitch')->once();
        });

        $this->create($this->payload())->assertCreated();
    }

    public function test_records_kyc_api_account_and_audit_without_secrets(): void
    {
        $r = $this->create($this->payload())->assertCreated();

        $this->assertDatabaseHas('kyc_api_accounts', [
            'reference' => 'kyc-1', 'user_id' => (int) $r->json('account.code'), 'nid' => '1990123456789', 'source' => 'Self sign-up',
        ]);

        $audit = AuditLog::where('action', 'kyc_api.account_created')->latest('id')->firstOrFail();
        $json = json_encode($audit->getAttributes());
        $this->assertStringNotContainsString($r->json('account.password'), $json);
        foreach ($r->json('sip_accounts') as $s) {
            $this->assertStringNotContainsString($s['secret'], $json);
        }
    }

    /** Final review #1: the reply (with passwords) must be stored in the same commit as the accounts. */
    public function test_response_is_stored_before_any_post_commit_work(): void
    {
        $storedFirst = null;
        $this->mock(SipProvisioningService::class, function (MockInterface $m) use (&$storedFirst) {
            $m->shouldReceive('provision')->andReturnUsing(function () use (&$storedFirst) {
                $storedFirst ??= DB::table('kyc_api_idempotency')->where('key', 'kyc-registration-1')->whereNotNull('completed_at')->exists();
            });
            $m->shouldReceive('reloadSwitch')->andReturnNull();
        });

        $this->create($this->payload())->assertCreated();

        $this->assertTrue($storedFirst, 'the stored reply must already be committed when switch provisioning starts');
    }

    /** Final review #2: approvals for the same NID run one at a time, so the cap cannot be raced. */
    public function test_same_nid_busy_elsewhere_gives_409_and_creates_nothing(): void
    {
        config(['kyc_api.nid_lock_seconds' => 1]);
        $c = config('database.connections.mysql');
        $other = new \PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password']);
        $other->query("SELECT GET_LOCK('kycapi:nid:1990123456789', 5)")->fetchAll();

        try {
            $this->create($this->payload())
                ->assertStatus(409)
                ->assertExactJson(['message' => 'This customer is being processed, try again shortly.']);
            $this->assertSame(0, SipAccount::count());
        } finally {
            $other->query("SELECT RELEASE_LOCK('kycapi:nid:1990123456789')")->fetchAll();
        }
    }

    /** Final review minor #3 (upgraded): a suspended customer must not silently get new, unusable SIPs. */
    public function test_known_nid_with_inactive_client_is_refused(): void
    {
        $code = $this->create($this->payload(1, ['09603000001']))->assertCreated()->json('account.code');
        User::whereKey($code)->update(['status' => 'suspended']);

        $this->create($this->payload(2, ['09603000002']))
            ->assertStatus(409)
            ->assertExactJson(['message' => 'This customer\'s billing account is not active.']);
        $this->assertSame(1, SipAccount::count());
    }

    public function test_created_account_records_api_user(): void
    {
        $this->create($this->payload(1))->assertCreated();

        $this->assertSame(
            $this->kycClient->id,
            (int) \Illuminate\Support\Facades\DB::table('kyc_api_accounts')->where('reference', 'kyc-1')->value('kyc_api_client_id')
        );
        $audit = \App\Models\AuditLog::where('action', 'kyc_api.account_created')->latest('id')->first();
        $this->assertSame('KYC portal', $audit->new_values['api_user'] ?? null);
    }
}
