<?php

namespace Tests\Feature\KycApi;

use App\Models\AuditLog;
use App\Models\SipAccount;
use App\Services\SipProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycAccountsListAndResetTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    private int $tick = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureKycApi();
        $this->mock(SipProvisioningService::class, function (MockInterface $m) {
            $m->shouldReceive('provision')->andReturnNull();
            $m->shouldReceive('reloadSwitch')->andReturnNull();
        });
    }

    private function kyc(string $method, string $uri, ?array $payload = null, array $headers = [])
    {
        return $this->kycCall($method, $uri, $payload, $headers, timestamp: time() + $this->tick++);
    }

    /** Create one KYC customer with two numbers through the API itself. */
    private function provisioned(): array
    {
        return $this->kyc('POST', '/api/kyc/accounts', [
            'reference' => 'kyc-1', 'nid' => '1990123456789', 'full_name' => 'Rahim Uddin',
            'phone' => '01711000000', 'numbers' => ['09603000001', '09603000002'], 'source' => 'Agent Karim',
        ], ['Idempotency-Key' => 'kyc-registration-1'])->assertCreated()->json();
    }

    public function test_list_only_kyc_created(): void
    {
        $this->provisioned();
        SipAccount::factory()->create(['username' => '01999999999']); // pre-existing, not KYC

        $r = $this->kyc('GET', '/api/kyc/accounts')->assertOk();

        $this->assertSame(['09603000001', '09603000002'], collect($r->json('data'))->pluck('number')->sort()->values()->all());
        $row = collect($r->json('data'))->firstWhere('number', '09603000001');
        $this->assertSame('Rahim Uddin', $row['customer']);
        $this->assertSame('09603000001', $row['login']);
        $this->assertSame('Agent Karim', $row['source']);
        $this->assertArrayHasKey('account_code', $row);
        $this->assertArrayHasKey('last_ip', $row);
        $this->assertArrayHasKey('created_at', $row);
    }

    public function test_list_never_contains_secrets(): void
    {
        $created = $this->provisioned();

        $body = $this->kyc('GET', '/api/kyc/accounts')->assertOk()->getContent();

        $this->assertStringNotContainsString('"password"', $body);
        $this->assertStringNotContainsString('"secret"', $body);
        foreach ($created['sip_accounts'] as $s) {
            $this->assertStringNotContainsString($s['secret'], $body);
        }
    }

    public function test_reset_changes_password_and_returns_it(): void
    {
        $created = $this->provisioned();
        $old = $created['sip_accounts'][0]['secret'];

        $r = $this->kyc('POST', '/api/kyc/sip-accounts/09603000001/reset-password')->assertOk();

        $new = $r->json('secret');
        $this->assertSame('09603000001', $r->json('number'));
        $this->assertSame(16, strlen($new));
        $this->assertNotSame($old, $new);
        $this->assertSame($new, SipAccount::where('username', '09603000001')->value('password'));

        $audit = AuditLog::where('action', 'kyc_api.sip_password_reset')->firstOrFail();
        $this->assertStringNotContainsString($new, json_encode($audit->getAttributes()));
    }

    public function test_reset_404_for_non_kyc_sip(): void
    {
        $sip = SipAccount::factory()->create(['username' => '01999999999', 'password' => 'KeepThisOne123']);

        $this->kyc('POST', '/api/kyc/sip-accounts/01999999999/reset-password')
            ->assertNotFound()->assertExactJson(['message' => 'SIP account not found.']);
        $this->assertSame('KeepThisOne123', $sip->fresh()->password);
    }

    public function test_reset_404_for_unknown_number(): void
    {
        $this->kyc('POST', '/api/kyc/sip-accounts/09600000000/reset-password')
            ->assertNotFound()->assertExactJson(['message' => 'SIP account not found.']);
    }

    /** A SIP account an admin adds by hand to a KYC client was not created by the API: hands off. */
    public function test_manually_added_sip_on_kyc_client_is_not_listed_or_reset(): void
    {
        $created = $this->provisioned();
        $manual = SipAccount::factory()->create([
            'user_id' => (int) $created['account']['code'], 'username' => '01888888888', 'password' => 'AdminMadeThis1',
        ]);

        $numbers = collect($this->kyc('GET', '/api/kyc/accounts')->json('data'))->pluck('number')->all();
        $this->assertNotContains('01888888888', $numbers);

        $this->kyc('POST', '/api/kyc/sip-accounts/01888888888/reset-password')->assertNotFound();
        $this->assertSame('AdminMadeThis1', $manual->fresh()->password);
    }

    /** After a reset, a phone registered with the old password must be dropped, not left ringing. */
    public function test_reset_drops_live_registrations(): void
    {
        $this->provisioned();
        $this->mock(SipProvisioningService::class, function (MockInterface $m) {
            $m->shouldReceive('deprovision')->once()->withArgs(fn ($sip) => $sip->username === '09603000001');
            $m->shouldReceive('provision')->never();
        });

        $this->kyc('POST', '/api/kyc/sip-accounts/09603000001/reset-password')->assertOk();
    }
}
