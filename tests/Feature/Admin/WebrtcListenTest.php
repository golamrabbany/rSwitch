<?php

namespace Tests\Feature\Admin;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WebrtcListenTest extends TestCase
{
    use RefreshDatabase;

    private const ENGINE = 'http://engine.test';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        config()->set('services.listen.token_secret', 'test-secret');
        config()->set('services.python_api.url', self::ENGINE);
        SystemSetting::seedDefaults();
    }

    private function user(string $role): User
    {
        $u = User::factory()->create(['role' => $role]);
        $u->assignRole($role);

        return $u;
    }

    private function enable(bool $on = true): void
    {
        SystemSetting::set('webrtc_listen_enabled', $on ? '1' : '0');
    }

    private function fakeEngineOk(): void
    {
        Http::fake([
            self::ENGINE . '/api/webrtc-listen/credential' => Http::response([
                'user' => 'wl-0123456789abcdef',
                'password' => 'sekrit-pass',
                'domain' => 'listen.example.com',
            ], 200),
        ]);
    }

    private function listen(User $u, array $body = ['linked_id' => '100.1', 'caller' => '01711', 'callee' => '8801999'])
    {
        return $this->actingAs($u)->postJson(route('admin.active-calls.webrtc-listen'), $body);
    }

    public function test_setting_is_seeded_and_defaults_off(): void
    {
        $this->assertFalse(SystemSetting::get('webrtc_listen_enabled', false));
        $this->assertSame('listen', SystemSetting::find('webrtc_listen_enabled')->group);
    }

    public function test_super_admin_gets_credentials_and_engine_receives_signed_token(): void
    {
        $this->enable();
        $this->fakeEngineOk();

        $this->listen($this->user('super_admin'))
            ->assertOk()
            ->assertJson([
                'user' => 'wl-0123456789abcdef',
                'password' => 'sekrit-pass',
                'domain' => 'listen.example.com',
            ])
            ->assertJsonStructure(['ws_url']);

        Http::assertSent(function ($req) {
            $claims = \App\Services\ListenTokenService::fromConfig()->verify($req['token'] ?? '');

            return $req->url() === self::ENGINE . '/api/webrtc-listen/credential'
                && $claims && $claims['lid'] === '100.1';
        });
    }

    public function test_ws_url_is_same_origin_listen_sip(): void
    {
        $this->enable();
        $this->fakeEngineOk();

        $r = $this->listen($this->user('super_admin'))->assertOk();
        $this->assertMatchesRegularExpression('#^wss?://[^/]+/listen-sip$#', $r->json('ws_url'));
    }

    public function test_ws_url_is_ws_on_plain_http_and_wss_when_https_is_forced(): void
    {
        $this->enable();
        $this->fakeEngineOk();
        $sa = $this->user('super_admin');

        $plain = $this->listen($sa)->assertOk()->json('ws_url');
        $this->assertStringStartsWith('ws://', $plain);

        // AppServiceProvider forces https behind Cloudflare Flexible SSL (isSecure() stays false).
        \Illuminate\Support\Facades\URL::forceScheme('https');
        $secure = $this->listen($sa)->assertOk()->json('ws_url');
        $this->assertStringStartsWith('wss://', $secure);
        $this->assertStringEndsWith('/listen-sip', $secure);
    }

    public function test_turning_the_switch_off_takes_effect_immediately(): void
    {
        $this->fakeEngineOk();
        $sa = $this->user('super_admin');
        $this->enable();

        // Prime the 300 s cache with "on" through both endpoints.
        $this->listen($sa)->assertOk();
        $this->actingAs($sa)->get('/listen-sip-auth')->assertNoContent();

        $this->actingAs($sa)->put(route('admin.settings.update'), [
            'settings' => ['webrtc_listen_enabled' => '0'],
        ])->assertRedirect();

        $this->listen($sa)->assertStatus(409)->assertJson(['error' => 'disabled']);
        $this->actingAs($sa)->get('/listen-sip-auth')->assertForbidden();
    }

    public function test_audit_row_has_wl_user_and_never_the_password(): void
    {
        $this->enable();
        $this->fakeEngineOk();
        $sa = $this->user('super_admin');

        $this->listen($sa)->assertOk();

        $this->assertDatabaseHas('audit_logs', ['user_id' => $sa->id, 'action' => 'call.listen.request']);
        $row = \App\Models\AuditLog::where('action', 'call.listen.request')->first();
        $json = json_encode($row->toArray());
        $this->assertStringContainsString('wl-0123456789abcdef', $json);
        $this->assertStringContainsString('"webrtc"', $json);
        $this->assertStringNotContainsString('sekrit-pass', $json);
    }

    public function test_non_super_admin_roles_are_forbidden(): void
    {
        $this->enable();
        $this->fakeEngineOk();

        foreach (['admin', 'recharge_admin', 'reseller', 'client'] as $role) {
            $this->listen($this->user($role))->assertForbidden();
            $this->actingAs($this->user($role))->get('/listen-sip-auth')->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_disabled_switch_gives_409(): void
    {
        $this->fakeEngineOk();

        $this->listen($this->user('super_admin'))
            ->assertStatus(409)->assertJson(['error' => 'disabled']);
        Http::assertNothingSent();
    }

    public function test_engine_404_maps_to_410(): void
    {
        $this->enable();
        Http::fake([self::ENGINE . '/*' => Http::response(['error' => 'call_ended'], 404)]);

        $this->listen($this->user('super_admin'))
            ->assertStatus(410)->assertJson(['error' => 'call_ended']);
    }

    public function test_engine_failure_maps_to_502(): void
    {
        $this->enable();
        Http::fake([self::ENGINE . '/*' => Http::response(['detail' => 'boom'], 500)]);

        $this->listen($this->user('super_admin'))->assertStatus(502);
    }

    public function test_engine_unreachable_maps_to_502(): void
    {
        $this->enable();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));

        $this->listen($this->user('super_admin'))->assertStatus(502);
    }

    public function test_requires_linked_id(): void
    {
        $this->enable();
        $this->listen($this->user('super_admin'), [])->assertStatus(422);
    }

    public function test_settings_update_takes_effect_immediately(): void
    {
        $this->fakeEngineOk();
        $sa = $this->user('super_admin');

        $this->listen($sa)->assertStatus(409); // primes the cache with "off"

        $this->actingAs($sa)->put(route('admin.settings.update'), [
            'settings' => ['webrtc_listen_enabled' => '1'],
        ])->assertRedirect();

        $this->listen($sa)->assertOk();
    }

    public function test_auth_check_204_when_super_admin_and_enabled(): void
    {
        $this->enable();
        $this->actingAs($this->user('super_admin'))->get('/listen-sip-auth')->assertNoContent();
    }

    public function test_auth_check_403_when_disabled(): void
    {
        $this->actingAs($this->user('super_admin'))->get('/listen-sip-auth')->assertForbidden();
    }

    public function test_auth_check_401_for_guest_not_redirect(): void
    {
        $this->enable();
        $this->get('/listen-sip-auth')->assertStatus(401);
    }
}
