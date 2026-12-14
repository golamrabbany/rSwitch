<?php

namespace Tests\Feature\Admin;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TrunkChannelLimitSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_adds_trunk_channel_limit_mode_as_enforce(): void
    {
        $row = DB::table('system_settings')->where('key', 'trunk_channel_limit_mode')->first();

        $this->assertNotNull($row);
        $this->assertSame('enforce', $row->value);
        $this->assertSame('sip', $row->group);
        $this->assertSame(52, (int) $row->sort_order);
        $this->assertSame('Trunk channel limit', $row->label);
    }

    public function test_settings_page_offers_a_mode_select_and_validates(): void
    {
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $super = User::factory()->create(['role' => 'super_admin']);
        $super->assignRole('super_admin');

        $html = $this->actingAs($super)->get(route('admin.settings.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select id="setting_trunk_channel_limit_mode"\s+name="settings\[trunk_channel_limit_mode\]"/', $html);

        $this->actingAs($super)->put(route('admin.settings.update'), ['settings' => ['trunk_channel_limit_mode' => 'bogus']])
            ->assertSessionHasErrors('settings.trunk_channel_limit_mode');
        $this->actingAs($super)->put(route('admin.settings.update'), ['settings' => ['trunk_channel_limit_mode' => 'log']])
            ->assertSessionHasNoErrors();
        $this->assertSame('log', SystemSetting::where('key', 'trunk_channel_limit_mode')->value('value'));
    }
}
