<?php

namespace Tests\Feature\Admin;

use App\Models\SystemSetting;
use App\Models\User;
use App\Support\SwitchCodecs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Codec choices = what FreeSWITCH negotiates (PCMU, PCMA, G729): ulaw, alaw, g729. */
class SwitchCodecsTest extends TestCase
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

    private function setCodecs(string $value): void
    {
        SystemSetting::updateOrCreate(['key' => 'default_codec_allow'], ['value' => $value, 'type' => 'string', 'group' => 'sip']);
        Cache::flush();
    }

    public function test_available_keeps_only_codecs_the_switch_has(): void
    {
        $this->setCodecs('ulaw,alaw,opus');
        $this->assertSame('ulaw,alaw', SwitchCodecs::available());
        $this->setCodecs('g729, OPUS ,ulaw');
        $this->assertSame('ulaw,g729', SwitchCodecs::available());
        $this->setCodecs('opus,silk');
        $this->assertSame('ulaw,alaw,g729', SwitchCodecs::available());
    }

    public function test_settings_page_offers_only_switch_codecs(): void
    {
        $this->setCodecs('ulaw,alaw,opus');
        $html = $this->actingAs($this->super)->get(route('admin.settings.index'))->assertOk()->getContent();
        foreach (['ulaw', 'alaw', 'g729'] as $c) {
            $this->assertStringContainsString("\\u0022value\\u0022:\\u0022$c\\u0022", $html);
        }
        foreach (['opus', 'silk', 'h264', 'vp8', 'g722'] as $c) {
            $this->assertStringNotContainsString("\\u0022value\\u0022:\\u0022$c\\u0022", $html);
        }
        $this->assertStringNotContainsString('videoCodecs', $html);
    }

    public function test_saving_an_unsupported_codec_is_refused(): void
    {
        $this->setCodecs('ulaw,alaw,opus');
        SystemSetting::updateOrCreate(['key' => 'kyc_api_codecs'], ['value' => 'ulaw,alaw,g729', 'type' => 'string', 'group' => 'kyc_api']);
        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['default_codec_allow' => 'ulaw,opus']])
            ->assertSessionHasErrors('settings.default_codec_allow');
        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['default_codec_allow' => '']])
            ->assertSessionHasErrors('settings.default_codec_allow');
        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['default_codec_allow' => 'ulaw,alaw,g729']])
            ->assertSessionHasNoErrors();
        $this->assertSame('ulaw,alaw,g729', SystemSetting::where('key', 'default_codec_allow')->value('value'));

        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['kyc_api_codecs' => 'ulaw,opus']])
            ->assertSessionHasErrors('settings.kyc_api_codecs');
        $this->actingAs($this->super)->put(route('admin.settings.update'), ['settings' => ['kyc_api_codecs' => 'alaw,g729']])
            ->assertSessionDoesntHaveErrors('settings.kyc_api_codecs');
    }

    public function test_sip_and_trunk_forms_offer_only_switch_codecs(): void
    {
        $this->setCodecs('ulaw,alaw,g729,opus');
        foreach ([route('admin.sip-accounts.create'), route('admin.trunks.create')] as $url) {
            $html = $this->actingAs($this->super)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('g729', $html);
            foreach (['opus', 'g722', 'gsm', 'ilbc'] as $c) {
                $this->assertStringNotContainsString("'$c'", $html, "$url offers $c");
                $this->assertStringNotContainsString("\\u0022$c\\u0022", $html, "$url offers $c");
                $this->assertStringNotContainsString(",$c", $html, "$url offers $c");
            }
        }
    }
}
