<?php

namespace Tests\Feature\Admin;

use App\Models\Trunk;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** trunks.max_channels is enforced by the engine (trunk_channel_limit_mode): 0 = no limit. */
class TrunkMaxChannelsFormTest extends TestCase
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

    public function test_zero_means_no_limit_and_is_accepted(): void
    {
        $trunk = Trunk::factory()->create();
        $this->actingAs($this->super)->put(route('admin.trunks.update', $trunk), ['max_channels' => 0])
            ->assertSessionDoesntHaveErrors('max_channels');
        $this->actingAs($this->super)->put(route('admin.trunks.update', $trunk), ['max_channels' => -1])
            ->assertSessionHasErrors('max_channels');
    }

    public function test_forms_say_zero_is_no_limit(): void
    {
        $trunk = Trunk::factory()->create();
        foreach ([route('admin.trunks.create'), route('admin.trunks.edit', $trunk)] as $url) {
            $html = $this->actingAs($this->super)->get($url)->assertOk()->getContent();
            $this->assertMatchesRegularExpression('/name="max_channels"[^>]*min="0"/', $html);
            $this->assertStringContainsString('0 = no limit', $html);
        }
    }
}
