<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\KycApi\KycApiSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class KycApiSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        SystemSetting::seedDefaults();
    }

    private function settings(): KycApiSettings
    {
        return app(KycApiSettings::class);
    }

    private function makeReady(?User $parent = null): User
    {
        $parent ??= User::factory()->reseller()->create(['status' => 'active']);
        KycApiClient::create([
            'name'           => 'KYC portal',
            'token_sha256'   => hash('sha256', 'test-token'),
            'signing_secret' => 'test-secret',
            'allowed_ips'    => ['10.9.9.9'],
        ]);
        SystemSetting::set('kyc_api_enabled', '1');
        SystemSetting::set('kyc_api_parent_id', (string) $parent->id);
        SystemSetting::set('kyc_api_rate_group_id', (string) RateGroup::factory()->create()->id);

        return $parent;
    }

    private function superAdmin(): User
    {
        $u = User::factory()->create(['role' => 'super_admin']);
        $u->assignRole('super_admin');

        return $u;
    }

    public function test_not_ready_by_default(): void
    {
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_ready_when_secrets_ips_enabled_parent_and_rate_group_set(): void
    {
        $this->makeReady();
        $this->assertTrue($this->settings()->isReady());
    }

    public function test_not_ready_when_disabled(): void
    {
        $this->makeReady();
        SystemSetting::set('kyc_api_enabled', '0');
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_not_ready_without_active_client(): void
    {
        $this->makeReady();
        KycApiClient::query()->update(['is_active' => false]);
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_ready_ignores_env_credentials(): void
    {
        $this->makeReady();
        KycApiClient::query()->delete();
        config([
            'kyc_api.legacy.token_sha256'   => hash('sha256', 'test-token'),
            'kyc_api.legacy.signing_secret' => 'test-secret',
            'kyc_api.legacy.allowed_ips'    => ['10.9.9.9'],
        ]);
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_not_ready_when_parent_is_not_a_reseller(): void
    {
        $this->makeReady(User::factory()->client()->create());
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_not_ready_when_parent_reseller_suspended(): void
    {
        $this->makeReady(User::factory()->reseller()->create(['status' => 'suspended']));
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_defaults(): void
    {
        $s = $this->settings();
        $this->assertSame(2, $s->channelsPerSip());
        $this->assertSame(5, $s->maxSipPerCustomer());
        $this->assertSame('0.0000', $s->signupBalance());
        $this->assertSame('ulaw,alaw,g729', $s->codecs());
    }

    public function test_allowed_ips_parsed_from_env_list(): void
    {
        $this->assertSame(['1.2.3.4', '5.6.7.8'], KycApiSettings::parseIpList(' 1.2.3.4, ,5.6.7.8 '));
        $this->assertSame([], KycApiSettings::parseIpList(null));
    }

    public function test_settings_page_shows_kyc_api_group(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('KYC API')
            ->assertSee('settings[kyc_api_parent_id]', false);
    }

    public function test_settings_update_rejects_unknown_rate_group(): void
    {
        $this->actingAs($this->superAdmin())
            ->put(route('admin.settings.update'), ['settings' => ['kyc_api_rate_group_id' => '999999']])
            ->assertSessionHasErrors('settings.kyc_api_rate_group_id');
        $this->assertSame('', (string) SystemSetting::find('kyc_api_rate_group_id')->value);
    }

    public function test_settings_update_rejects_non_reseller_parent(): void
    {
        $client = User::factory()->client()->create();
        $this->actingAs($this->superAdmin())
            ->put(route('admin.settings.update'), ['settings' => ['kyc_api_parent_id' => (string) $client->id]])
            ->assertSessionHasErrors('settings.kyc_api_parent_id');
    }

    public function test_settings_update_rejects_channels_out_of_range(): void
    {
        $admin = $this->superAdmin();
        foreach (['0', '31'] as $bad) {
            $this->actingAs($admin)
                ->put(route('admin.settings.update'), ['settings' => ['kyc_api_channels_per_sip' => $bad]])
                ->assertSessionHasErrors('settings.kyc_api_channels_per_sip');
        }
        $this->actingAs($admin)
            ->put(route('admin.settings.update'), ['settings' => ['kyc_api_channels_per_sip' => '30']])
            ->assertSessionHasNoErrors();
        $this->assertSame(30, $this->settings()->channelsPerSip());
    }

    public function test_settings_update_accepts_valid_parent_and_rate_group(): void
    {
        $reseller = User::factory()->reseller()->create();
        $rg = RateGroup::factory()->create();
        $this->actingAs($this->superAdmin())
            ->put(route('admin.settings.update'), ['settings' => [
                'kyc_api_parent_id'     => (string) $reseller->id,
                'kyc_api_rate_group_id' => (string) $rg->id,
                'kyc_api_signup_balance' => '25.5',
            ]])
            ->assertSessionHasNoErrors();
        $this->assertSame($reseller->id, $this->settings()->parent()?->id);
        $this->assertSame($rg->id, $this->settings()->rateGroupId());
        $this->assertSame('25.5000', $this->settings()->signupBalance());
    }

    public function test_credentials_command_prints_token_secret_and_hash(): void
    {
        Artisan::call('kyc-api:credentials');
        $out = Artisan::output();

        $this->assertMatchesRegularExpression('/^BILLING_API_TOKEN=(\S{48})$/m', $out);
        preg_match('/^BILLING_API_TOKEN=(\S{48})$/m', $out, $t);
        preg_match('/^KYC_API_TOKEN_SHA256=([0-9a-f]{64})$/m', $out, $h);
        preg_match('/^KYC_API_SIGNING_SECRET=([0-9a-f]{64})$/m', $out, $s1);
        preg_match('/^BILLING_API_SIGNING_SECRET=([0-9a-f]{64})$/m', $out, $s2);

        $this->assertSame(hash('sha256', $t[1]), $h[1] ?? null);
        $this->assertSame($s1[1] ?? 'a', $s2[1] ?? 'b');
    }
}
