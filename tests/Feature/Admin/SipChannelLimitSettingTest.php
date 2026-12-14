<?php

namespace Tests\Feature\Admin;

use App\Models\SipAccount;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Max Channels 1-300 on admin forms; System Setting sip_channel_limit_mode. */
class SipChannelLimitSettingTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->super = User::factory()->create(['role' => 'super_admin']);
        $this->super->assignRole('super_admin');
    }

    public function test_migration_seeds_log_mode(): void
    {
        $this->assertSame('log', SystemSetting::get('sip_channel_limit_mode'));
    }

    public function test_settings_page_offers_the_three_modes_and_validates(): void
    {
        $html = $this->actingAs($this->super)->get(route('admin.settings.index'))->assertOk()->getContent();
        $this->assertStringContainsString('name="settings[sip_channel_limit_mode]"', $html);
        $this->assertStringContainsString('value="enforce"', $html);

        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['sip_channel_limit_mode' => 'bogus']])
            ->assertSessionHasErrors('settings.sip_channel_limit_mode');
        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['sip_channel_limit_mode' => 'enforce']])
            ->assertSessionHasNoErrors();
        $this->assertSame('enforce', SystemSetting::where('key', 'sip_channel_limit_mode')->value('value'));
    }

    public function test_bulk_edit_allows_300_not_301(): void
    {
        $client = User::factory()->create(['role' => 'client', 'parent_id' => $this->super->id]);
        $sip = SipAccount::factory()->create(['user_id' => $client->id, 'max_channels' => 2]);

        $this->actingAs($this->super)->post(route('admin.sip-accounts.bulk-edit'), ['mode' => 'selected', 'ids' => [$sip->id], 'max_channels' => 301])
            ->assertSessionHasErrors('max_channels');
        $this->actingAs($this->super)->post(route('admin.sip-accounts.bulk-edit'), ['mode' => 'selected', 'ids' => [$sip->id], 'max_channels' => 300])
            ->assertSessionHas('success');
        $this->assertSame(300, $sip->fresh()->max_channels);
    }

    public function test_edit_form_says_1_to_300(): void
    {
        $client = User::factory()->create(['role' => 'client', 'parent_id' => $this->super->id]);
        $sip = SipAccount::factory()->create(['user_id' => $client->id]);
        $html = $this->actingAs($this->super)->get(route('admin.sip-accounts.edit', $sip))->assertOk()->getContent();
        $this->assertStringContainsString('Concurrent call limit (1-300)', $html);
    }
}
