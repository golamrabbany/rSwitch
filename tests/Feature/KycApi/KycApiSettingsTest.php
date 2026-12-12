<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\KycApi\KycApiSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            'name'        => 'KYC portal',
            'username'    => 'kyc_portal',
            'password'    => 'correct-horse-battery',
            'allowed_ips' => ['10.9.9.9'],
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

    public function test_no_reseller_means_direct_clients_under_oldest_active_super_admin(): void
    {
        $retired = User::factory()->create(['role' => 'super_admin', 'status' => 'suspended']);
        $sa = $this->superAdmin();
        $this->superAdmin(); // a newer one is not chosen
        $this->makeReady();
        SystemSetting::set('kyc_api_parent_id', '');

        $this->assertTrue($this->settings()->isDirect());
        $this->assertTrue($this->settings()->isReady());
        $this->assertSame($sa->id, $this->settings()->parent()->id);
        $this->assertNull($this->settings()->sipRanges());
        $this->assertNotSame($retired->id, $this->settings()->parent()->id);
    }

    public function test_no_reseller_and_no_active_super_admin_is_not_ready(): void
    {
        $this->makeReady();
        SystemSetting::set('kyc_api_parent_id', '0');

        $this->assertTrue($this->settings()->isDirect());
        $this->assertNull($this->settings()->parent());
        $this->assertFalse($this->settings()->isReady());
    }

    public function test_reseller_set_uses_its_ranges_and_is_not_direct(): void
    {
        $parent = $this->makeReady(User::factory()->reseller()->create(['status' => 'active', 'sip_ranges' => [['start' => '09603000001', 'end' => '09603000099']]]));

        $this->assertFalse($this->settings()->isDirect());
        $this->assertSame($parent->id, $this->settings()->parent()->id);
        $this->assertEquals([['start' => '09603000001', 'end' => '09603000099']], $this->settings()->sipRanges());
    }

    public function test_settings_page_offers_no_reseller_option(): void
    {
        $this->makeReady();
        $this->actingAs($this->superAdmin())->get(route('admin.settings.index'))
            ->assertSee('No reseller — direct clients');
    }

    public function test_clearing_the_reseller_in_settings_switches_to_direct_clients(): void
    {
        $sa = $this->superAdmin();
        $this->makeReady();
        $this->assertFalse($this->settings()->isDirect());

        $this->actingAs($sa)->put(route('admin.settings.update'), ['settings' => ['kyc_api_parent_id' => '']])
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->settings()->isDirect());
        $this->assertTrue($this->settings()->isReady());
        $this->assertSame($sa->id, $this->settings()->parent()->id);
    }

    public function test_defaults(): void
    {
        $s = $this->settings();
        $this->assertSame(2, $s->channelsPerSip());
        $this->assertSame(5, $s->maxSipPerCustomer());
        $this->assertSame('0.0000', $s->signupBalance());
        $this->assertSame('ulaw,alaw,g729', $s->codecs());
    }

    public function test_settings_page_shows_kyc_api_group(): void
    {
        $this->actingAs($this->superAdmin())
            ->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('KYC API')
            ->assertSee('settings[kyc_api_parent_id]', false)
            ->assertSee('no active API user yet')
            ->assertSee(route('admin.kyc-api-clients.index'), false);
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
}
