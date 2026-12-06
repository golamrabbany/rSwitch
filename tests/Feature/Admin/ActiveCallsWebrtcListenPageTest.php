<?php

namespace Tests\Feature\Admin;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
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
        // Every host candidate (mDNS or a raw/RFC1918/IPv6 address) gets the placeholder.
        $this->assertStringContainsString("\\S+( \\d+ typ host\\b)/gm", $html);
        $this->assertStringContainsString("sdp: (e) => { if (e.originator === 'local') e.sdp = listenSdpForFreeswitch(e.sdp); }", $html);

        // Classic listening is still wired as the fallback.
        $this->assertStringContainsString(
            'window.LISTEN_TOKEN_URL = "' . route('admin.active-calls.listen-token') . '"',
            $html,
        );
        $this->assertStringContainsString('/ws/listen?token=', $html);
    }

    public function test_switch_off_renders_no_listen_button_and_no_jssip(): void
    {
        $html = $this->page($this->user('super_admin'))->getContent();

        $this->assertStringContainsString('window.LISTEN_ENABLED = false;', $html);
        $this->assertStringContainsString('window.WEBRTC_LISTEN_ENABLED = false;', $html);
        $this->assertStringNotContainsString('jssip.min.js', strtolower($html));
        $this->assertDoesNotMatchRegularExpression('#<th[^>]*>Listen</th>#', $html);
        $this->assertStringContainsString('${window.LISTEN_ENABLED ? `<td', $html);
    }

    public function test_switch_on_renders_listen_button_column(): void
    {
        SystemSetting::set('webrtc_listen_enabled', '1');

        $html = $this->page($this->user('super_admin'))->getContent();

        $this->assertStringContainsString('window.LISTEN_ENABLED = true;', $html);
        $this->assertMatchesRegularExpression('#<th[^>]*>Listen</th>#', $html);
    }

    public function test_regular_admin_gets_no_listen_modal_or_jssip_even_when_switch_on(): void
    {
        SystemSetting::set('webrtc_listen_enabled', '1');

        $html = $this->page($this->user('admin'))->getContent();

        $this->assertStringNotContainsString('jssip.min.js', strtolower($html));
        $this->assertStringNotContainsString('x-data="listenModal()"', $html);
        $this->assertStringContainsString('window.WEBRTC_LISTEN_ENABLED = false;', $html);
    }

    /**
     * Runs the page's own listen script (the rendered <script> block that defines
     * listenSdpForFreeswitch and listenModal) under node, followed by $js, which must
     * print one JSON value. Real JavaScript semantics, not a PHP regex look-alike.
     */
    private function runPageJs(string $js): mixed
    {
        $node = (new ExecutableFinder())->find('node');
        if (! $node) {
            $this->markTestSkipped('node is not installed');
        }
        SystemSetting::set('webrtc_listen_enabled', '1');
        $html = $this->page($this->user('super_admin'))->getContent();
        $this->assertSame(1, preg_match('#<script>\s*(// FreeSWITCH 1\.10 drops mDNS.*?function listenModal\(\).*?)</script>#s', $html, $m));

        $file = tempnam(sys_get_temp_dir(), 'listen-js-');
        file_put_contents($file, $m[1] . "\n;(async () => {\n" . $js . "\n})();\n");
        try {
            $p = new Process([$node, $file]);
            $p->mustRun();
        } finally {
            @unlink($file);
        }

        return json_decode(trim($p->getOutput()), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_offer_fixup_replaces_every_host_candidate_and_keeps_srflx_and_relay(): void
    {
        $in = [
            'v=0',
            'a=candidate:1 1 udp 2122260223 8a2b5c3d-1e2f-4a5b-9c8d-7e6f5a4b3c2d.local 54321 typ host generation 0 network-id 1',
            'a=candidate:2 1 udp 2122260223 192.168.1.20 54322 typ host generation 0 network-id 1',
            'a=candidate:3 1 udp 2122129151 2001:db8::1 54323 typ host generation 0 network-id 2',
            'a=candidate:4 1 tcp 1518280447 10.0.0.5 9 typ host tcptype active generation 0',
            'a=candidate:5 1 udp 1686052607 203.0.113.7 61000 typ srflx raddr 192.168.1.20 rport 54322 generation 0',
            'a=candidate:6 1 udp 41885439 198.51.100.9 3478 typ relay raddr 203.0.113.7 rport 61000 generation 0',
            'a=rtcp-mux',
        ];
        $out = $this->runPageJs('console.log(JSON.stringify(listenSdpForFreeswitch(' . json_encode(implode("\r\n", $in) . "\r\n") . ').split("\\r\\n")));');

        $this->assertSame([
            'v=0',
            'a=candidate:1 1 udp 2122260223 127.0.0.1 54321 typ host generation 0 network-id 1',
            'a=candidate:2 1 udp 2122260223 127.0.0.1 54322 typ host generation 0 network-id 1',
            'a=candidate:3 1 udp 2122129151 127.0.0.1 54323 typ host generation 0 network-id 2',
            'a=candidate:4 1 tcp 1518280447 127.0.0.1 9 typ host tcptype active generation 0',
            $in[5],
            $in[6],
            'a=rtcp-mux',
            '',
        ], $out);
    }

    public function test_listen_socket_says_ws_in_via_because_nginx_ends_tls(): void
    {
        // Behind Cloudflare the page is https, so JsSIP would put "Via: SIP/2.0/WSS"; nginx
        // ends TLS and FreeSWITCH (ws-binding only) then answers into a transport it does not
        // have: no 407, no 100, the listen hangs at "Connecting" (RG, 6 Dec 2026).
        $out = $this->runPageJs(<<<'JS'
            globalThis.JsSIP = { WebSocketInterface: function (url) { this.url = url; this.via_transport = 'WSS'; } };
            const s = listenSocket('wss://example.test/listen-sip');
            console.log(JSON.stringify([s.url, s.via_transport, s instanceof JsSIP.WebSocketInterface]));
            JS);

        $this->assertSame(['wss://example.test/listen-sip', 'WS', true], $out);
    }

    public function test_switch_turned_off_after_page_load_says_so_instead_of_trying_classic(): void
    {
        SystemSetting::set('webrtc_listen_enabled', '1');
        $html = $this->page($this->user('super_admin'))->getContent();

        // One switch for all listening: a 409 means classic is refused too.
        $this->assertStringContainsString("if (resp.status === 409) return this._rtcFail('Listening is turned off.', false);", $html);
    }

    public function test_play_restarts_a_webrtc_listen_only_when_none_is_in_progress(): void
    {
        $out = $this->runPageJs(<<<'JS'
            const result = {};
            for (const state of ['idle', 'connecting', 'calling', 'ringing', 'confirmed', 'live', 'stopped', 'failed', 'ended']) {
                const m = listenModal();
                m.$refs = { rtcAudio: null };
                m.mode = 'webrtc';
                m.rtcState = state;
                m._detail = { linkedId: 'x' };
                let starts = 0;
                m.startWebrtc = () => { starts++; };
                await m.play();
                result[state] = starts;
            }
            console.log(JSON.stringify(result));
            JS);

        // While an attempt is under way, Play must not abort it, mint another
        // credential and write another call.listen.request row.
        $this->assertSame([
            'idle' => 1, 'connecting' => 0, 'calling' => 0, 'ringing' => 0, 'confirmed' => 0,
            'live' => 0, 'stopped' => 1, 'failed' => 1, 'ended' => 1,
        ], $out);
    }
}
