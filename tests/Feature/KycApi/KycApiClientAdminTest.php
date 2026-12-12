<?php

namespace Tests\Feature\KycApi;

use App\Models\AuditLog;
use App\Models\KycApiAccount;
use App\Models\KycApiClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycApiClientAdminTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        Route::middleware(['kyc.api'])->get('/api/kyc/_probe', fn () => response()->json(['ok' => true]));
        $this->configureKycApi();
        RateLimiter::clear('kyc-api-login');

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->admin->assignRole('super_admin');
    }

    /** Pull a "KEY=value" line out of a rendered page. */
    private static function line(string $html, string $key): ?string
    {
        return preg_match('/' . preg_quote($key, '/') . '=([A-Za-z0-9._-]+)/', $html, $m) ? $m[1] : null;
    }

    private function login(string $username, string $password): TestResponse
    {
        return $this->call('POST', '/api/kyc/auth/token', [], [], [], [
            'REMOTE_ADDR' => $this->kycIp, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['username' => $username, 'password' => $password]));
    }

    private function probe(?string $jwt = null): TestResponse
    {
        return $this->kycCall('GET', '/api/kyc/_probe', headers: $jwt ? ['Authorization' => 'Bearer ' . $jwt] : []);
    }

    private function store(array $data): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.store'), $data + [
            'name' => 'Second portal', 'username' => 'second_portal', 'allowed_ips' => $this->kycIp,
        ]);
    }

    public function test_admin_role_gets_403(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('admin.kyc-api-clients.index'))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.kyc-api-clients.store'), ['name' => 'X', 'username' => 'xx_x', 'allowed_ips' => '10.1.1.1', 'generate_password' => '1'])->assertForbidden();
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_super_admin_lists_clients(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertOk()
            ->assertSee('KYC portal')
            ->assertSee('kyc_portal')
            ->assertSee($this->kycIp)
            ->assertDontSee($this->kycPassword);
    }

    public function test_list_flags_user_without_password(): void
    {
        $this->kycClient->forceFill(['password' => null])->save();
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertSee('Set password')
            ->assertSee('Incomplete')
            ->assertSee('Not accepting requests yet');
    }

    public function test_list_shows_live_when_everything_is_set(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertSee('the KYC API is accepting requests')
            ->assertDontSee('Not accepting requests yet');
    }

    public function test_checklist_names_the_missing_ip(): void
    {
        $this->kycClient->update(['allowed_ips' => []]);
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertSee('Not accepting requests yet')
            ->assertSee('Add IP');
    }

    public function test_short_typed_password_reopens_dialog_with_error(): void
    {
        $this->actingAs($this->admin)->from(route('admin.kyc-api-clients.index'))
            ->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => 'short', '_client' => $this->kycClient->id])
            ->assertRedirect(route('admin.kyc-api-clients.index'));

        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->getContent();
        $this->assertStringContainsString('kycApiUsers(' . $this->kycClient->id . ')', $html);
        $this->assertStringContainsString('at least 12 characters', $html);
    }

    public function test_store_with_typed_password_then_login_works(): void
    {
        $page = $this->store(['password' => 'typed-password-123'])->assertRedirect(route('admin.kyc-api-clients.index'));
        $client = KycApiClient::where('username', 'second_portal')->sole();
        $this->assertTrue($client->checkPassword('typed-password-123'));
        $this->assertSame($this->admin->id, $client->created_by);

        $this->login('second_portal', 'typed-password-123')->assertOk();
    }

    public function test_store_with_generated_password_shown_once(): void
    {
        $html = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'Second portal', 'username' => 'second_portal', 'allowed_ips' => "10.9.9.9\n10.1.1.2, 10.9.9.9", 'generate_password' => '1'])
            ->assertOk()->getContent();

        $this->assertSame('second_portal', self::line($html, 'BILLING_API_USERNAME'));
        $password = self::line($html, 'BILLING_API_PASSWORD');
        $this->assertSame(24, strlen((string) $password));
        $this->assertSame(['10.9.9.9', '10.1.1.2'], KycApiClient::where('username', 'second_portal')->sole()->allowed_ips);

        $again = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->getContent();
        $this->assertStringNotContainsString($password, $again);

        $this->login('second_portal', $password)->assertOk();
    }

    public function test_store_requires_password_or_generate(): void
    {
        $this->store([])->assertSessionHasErrors('password');
        $this->store(['password' => 'short'])->assertSessionHasErrors('password');
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_username_rules(): void
    {
        foreach (['Upper_Case', 'has space', 'ab', str_repeat('a', 51), 'kyc_portal'] as $bad) {
            $this->store(['username' => $bad, 'generate_password' => '1'])->assertSessionHasErrors('username');
        }
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_store_rejects_invalid_ip_and_empty_list(): void
    {
        $this->store(['allowed_ips' => '10.1.1.1, 300.1.1.1', 'generate_password' => '1'])->assertSessionHasErrors('allowed_ips');
        $this->store(['allowed_ips' => ' , ', 'generate_password' => '1'])->assertSessionHasErrors('allowed_ips');
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_edit_without_password_keeps_it_and_does_not_revoke(): void
    {
        $jwt = $this->kycJwt();
        $this->actingAs($this->admin)
            ->put(route('admin.kyc-api-clients.update', $this->kycClient), ['name' => 'Renamed', 'username' => 'kyc_portal', 'allowed_ips' => $this->kycIp])
            ->assertRedirect(route('admin.kyc-api-clients.index'));

        $this->assertSame('Renamed', $this->kycClient->fresh()->name);
        $this->assertTrue($this->kycClient->fresh()->checkPassword($this->kycPassword));
        $this->probe($jwt)->assertOk();
    }

    public function test_update_ip_takes_effect_at_once(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.kyc-api-clients.update', $this->kycClient), ['name' => 'KYC portal', 'username' => 'kyc_portal', 'allowed_ips' => '2001:DB8:0:0::1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2001:db8::1'], $this->kycClient->fresh()->allowed_ips);
        $this->probe()->assertStatus(403);

        $this->kycIp = '2001:db8::1';
        $this->probe()->assertOk();
    }

    public function test_set_new_password_revokes_old_jwt(): void
    {
        $oldJwt = $this->kycJwt();
        $html = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.password', $this->kycClient), ['generate_password' => '1'])->getContent();
        $new = self::line($html, 'BILLING_API_PASSWORD');
        $this->assertSame(24, strlen((string) $new));

        $this->probe($oldJwt)->assertStatus(401);
        $this->login('kyc_portal', $this->kycPassword)->assertStatus(401);
        $this->login('kyc_portal', $new)->assertOk();
    }

    public function test_set_typed_password(): void
    {
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => 'another-typed-pass'])
            ->assertRedirect(route('admin.kyc-api-clients.index'));
        $this->assertTrue($this->kycClient->fresh()->checkPassword('another-typed-pass'));
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => 'short'])
            ->assertSessionHasErrors('password');
    }

    public function test_typed_password_that_looks_like_a_bcrypt_hash_is_hashed_and_works(): void
    {
        $typed = '$2y$12$' . str_repeat('a', 53); // a valid-looking bcrypt string, 60 chars
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => $typed])
            ->assertSessionHasNoErrors();

        $this->kycClient->refresh();
        $this->assertNotSame($typed, $this->kycClient->getAttributes()['password']);
        $this->assertTrue($this->kycClient->checkPassword($typed));
    }

    public function test_typed_password_over_72_bytes_is_refused(): void
    {
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => str_repeat('x', 73)])
            ->assertSessionHasErrors('password');
        // 72 bytes is the most bcrypt uses; multi-byte characters count by bytes.
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => str_repeat('অ', 25)])
            ->assertSessionHasErrors('password');
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $this->kycClient), ['password' => str_repeat('y', 72)])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->kycClient->refresh()->checkPassword(str_repeat('y', 72)));
    }

    public function test_disable_revokes_jwt_and_enable_needs_new_login(): void
    {
        $jwt = $this->kycJwt();
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.toggle', $this->kycClient))->assertRedirect();
        $this->assertFalse($this->kycClient->fresh()->is_active);
        $this->probe($jwt)->assertStatus(503); // the only API user is off → API not available

        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.toggle', $this->kycClient))->assertRedirect();
        $this->assertTrue($this->kycClient->fresh()->is_active);
        $this->probe($jwt)->assertStatus(401);
        $this->probe()->assertOk();
    }

    public function test_destroy_refused_when_accounts_exist(): void
    {
        $client = User::factory()->client()->create();
        KycApiAccount::create(['reference' => 'kyc-1', 'user_id' => $client->id, 'kyc_api_client_id' => $this->kycClient->id, 'nid' => '1234567890']);

        $this->actingAs($this->admin)->delete(route('admin.kyc-api-clients.destroy', $this->kycClient))
            ->assertRedirect()->assertSessionHas('error');
        $this->assertNotNull($this->kycClient->fresh());
    }

    public function test_destroy_unused_client(): void
    {
        $this->actingAs($this->admin)->delete(route('admin.kyc-api-clients.destroy', $this->kycClient))
            ->assertRedirect(route('admin.kyc-api-clients.index'));
        $this->assertNull($this->kycClient->fresh());
    }

    public function test_audit_and_log_have_no_password(): void
    {
        Log::spy();
        $this->store(['password' => 'typed-password-123']);
        $second = KycApiClient::where('username', 'second_portal')->sole();
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.password', $second), ['password' => 'second-typed-pass']);
        $this->actingAs($this->admin)->put(route('admin.kyc-api-clients.update', $second), ['name' => 'X', 'username' => 'second_portal', 'allowed_ips' => '10.1.1.1', 'password' => 'third-typed-pass']);

        $rows = AuditLog::where('action', 'like', 'kyc_api_client.%')->get();
        $this->assertGreaterThanOrEqual(3, $rows->count());
        $this->assertContains('kyc_api_client.password_changed', $rows->pluck('action')->all());
        $dump = $rows->map(fn ($r) => json_encode([$r->old_values, $r->new_values]))->implode("\n");
        foreach (['typed-password-123', 'second-typed-pass', 'third-typed-pass', (string) $second->fresh()->getAttributes()['password']] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
        Log::shouldNotHaveReceived('info', fn ($m, $c = []) => str_contains(json_encode($c), 'typed-pass'));
    }

    public function test_create_and_edit_pages_open_the_modal_on_the_list(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.create'))
            ->assertRedirect(route('admin.kyc-api-clients.index', ['modal' => 'create']));
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.edit', $this->kycClient))
            ->assertRedirect(route('admin.kyc-api-clients.index', ['edit' => $this->kycClient->id]));
    }

    public function test_list_page_holds_the_form_modal(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index', ['edit' => $this->kycClient->id]))->assertOk()->getContent();
        $this->assertStringContainsString('kycApiForm(', $html);
        $this->assertStringContainsString(route('admin.kyc-api-clients.store'), $html);
        $this->assertStringContainsString('\u0022open\u0022:\u0022edit:' . $this->kycClient->id . '\u0022', $html);
    }

    public function test_failed_create_reopens_modal_with_input_and_errors(): void
    {
        $this->actingAs($this->admin)->from(route('admin.kyc-api-clients.index'))
            ->post(route('admin.kyc-api-clients.store'), ['_form' => 'create', 'name' => 'Staging portal', 'username' => 'staging_portal', 'allowed_ips' => '300.1.1.1', 'generate_password' => '1'])
            ->assertRedirect(route('admin.kyc-api-clients.index'));

        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->getContent();
        $this->assertStringContainsString('\u0022open\u0022:\u0022create\u0022', $html);
        $this->assertStringContainsString('Staging portal', $html);
        $this->assertStringContainsString('Not a valid IP address: 300.1.1.1', $html);
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_failed_edit_reopens_that_users_modal(): void
    {
        $this->actingAs($this->admin)->from(route('admin.kyc-api-clients.index'))
            ->put(route('admin.kyc-api-clients.update', $this->kycClient), ['_form' => 'edit:' . $this->kycClient->id, 'name' => 'KYC portal', 'username' => 'Bad Name', 'allowed_ips' => $this->kycIp])
            ->assertRedirect(route('admin.kyc-api-clients.index'));

        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->getContent();
        $this->assertStringContainsString('\u0022open\u0022:\u0022edit:' . $this->kycClient->id . '\u0022', $html);
        $this->assertStringContainsString('lower-case letters', $html);
    }

    public function test_docs_page_for_super_admin_only(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.docs'))
            ->assertOk()
            ->assertSee('/kyc/auth/token')
            ->assertSee('/kyc/numbers/check')
            ->assertHeader('Cache-Control', 'no-store, private');

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->assignRole('admin');
        $this->actingAs($admin)->get(route('admin.kyc-api-clients.docs'))->assertForbidden();
    }

    public function test_list_links_to_docs(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertSee(route('admin.kyc-api-clients.docs'), false)
            ->assertSee('API documentation');
    }

    public function test_sidebar_lists_kyc_api_users_under_admin_management(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->assertOk()->getContent();

        $group = substr($html, strpos($html, 'Admin Management'), 3000);
        $this->assertMatchesRegularExpression(
            '#href="' . preg_quote(route('admin.kyc-api-clients.index'), '#') . '" class="nav-child active">KYC API Users#',
            $group
        );
    }
}
