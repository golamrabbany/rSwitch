<?php

namespace Tests\Feature\Admin;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Render-and-grep for the Active Calls listen modal (Blade x-data changes are
 * checked on the rendered page, not by eye).
 */
class ActiveCallsWebrtcListenPageTest extends TestCase
{
    use RefreshDatabase;

    private const JSSIP_SRC = 'https://cdn.jsdelivr.net/gh/versatica/JsSIP@3.10.1/dist/jssip.min.js';

    private const JSSIP_SRI = 'sha384-fQUOcZkAKFiG+v4v0n7aV0mnWsPkEJd8HrgYoeud1dC87von2/8G3ns1qzR/o0Ko';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        config()->set('services.python_api.url', 'http://engine.test');
        Http::fake(['*' => Http::response([], 503)]);
        SystemSetting::seedDefaults();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['role' => $role]);
        $u->assignRole($role);

        return $u;
    }

    private function page(User $u)
    {
        return $this->actingAs($u)->get(route('admin.operational-reports.active'))->assertOk();
    }

    public function test_switch_on_renders_webrtc_path_with_pinned_sri_jssip_and_keeps_classic(): void
    {
        SystemSetting::set('webrtc_listen_enabled', '1');

        $html = $this->page($this->user('super_admin'))->getContent();

        $this->assertStringContainsString('window.WEBRTC_LISTEN_ENABLED = true;', $html);
        $this->assertStringContainsString(
            'window.WEBRTC_LISTEN_URL = "' . route('admin.active-calls.webrtc-listen') . '"',
            $html,
        );
        // Pinned JsSIP with SRI + crossorigin, exactly once.
        $this->assertMatchesRegularExpression(
            '#<script src="' . preg_quote(self::JSSIP_SRC, '#') . '"\s+integrity="' . preg_quote(self::JSSIP_SRI, '#') . '"\s+crossorigin="anonymous"#',
            $html,
        );
        $this->assertSame(1, substr_count($html, 'jssip.min.js'));

        // WebRTC bits of the modal.
        $this->assertStringContainsString('startWebrtc(', $html);
        $this->assertStringContainsString('register: false', $html);
        $this->assertStringContainsString("audio: false, video: false", $html);
        $this->assertStringContainsString('offerToReceiveAudio: true', $html);
        $this->assertStringContainsString('<audio x-ref="rtcAudio" autoplay', $html);
        $this->assertStringContainsString('data-webrtc-state', $html);
        $this->assertStringContainsString('Use classic listen', $html);
        $this->assertStringNotContainsString('getUserMedia', $html);
        // mDNS (.local) candidates are swapped for a placeholder FreeSWITCH accepts
        // (it answers 488 to an offer with only .local candidates).
        $this->assertStringContainsString('function listenSdpForFreeswitch(sdp)', $html);
        // FreeSWITCH 1.10 answers without a=mid/BUNDLE: max-bundle makes Chrome refuse it.
        $this->assertStringContainsString("bundlePolicy: 'balanced'", $html);
        $this->assertStringNotContainsString("bundlePolicy: 'max-bundle'", $html);
        $this->assertStringContainsString("\\.local( \\d+ typ host)/gm", $html);
        $this->assertStringContainsString("sdp: (e) => { if (e.originator === 'local') e.sdp = listenSdpForFreeswitch(e.sdp); }", $html);

        // Classic listening is still wired as the fallback.
        $this->assertStringContainsString(
            'window.LISTEN_TOKEN_URL = "' . route('admin.active-calls.listen-token') . '"',
            $html,
        );
        $this->assertStringContainsString('/ws/listen?token=', $html);
    }

    public function test_switch_off_renders_classic_only_without_jssip(): void
    {
        $html = $this->page($this->user('super_admin'))->getContent();

        $this->assertStringContainsString('window.WEBRTC_LISTEN_ENABLED = false;', $html);
        $this->assertStringNotContainsString('jssip.min.js', strtolower($html));
        $this->assertStringContainsString(
            'window.LISTEN_TOKEN_URL = "' . route('admin.active-calls.listen-token') . '"',
            $html,
        );
        $this->assertStringContainsString('/ws/listen?token=', $html);
    }

    public function test_regular_admin_gets_no_listen_modal_or_jssip_even_when_switch_on(): void
    {
        SystemSetting::set('webrtc_listen_enabled', '1');

        $html = $this->page($this->user('admin'))->getContent();

        $this->assertStringNotContainsString('jssip.min.js', strtolower($html));
        $this->assertStringNotContainsString('x-data="listenModal()"', $html);
        $this->assertStringContainsString('window.WEBRTC_LISTEN_ENABLED = false;', $html);
    }
}
