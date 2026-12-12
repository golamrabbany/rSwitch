<?php

namespace Tests\Feature\KycApi;

use App\Models\AuditLog;
use App\Models\KycApiAccount;
use App\Models\KycApiClient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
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

        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->admin->assignRole('super_admin');
    }

    /** Pull a "KEY=value" line out of a rendered page. */
    private static function line(string $html, string $key): ?string
    {
        return preg_match('/' . preg_quote($key, '/') . '=([A-Za-z0-9]+)/', $html, $m) ? $m[1] : null;
    }

    private function probe(int $n): \Illuminate\Testing\TestResponse
    {
        return $this->kycCall('GET', '/api/kyc/_probe?n=' . $n, timestamp: time() + $n);
    }

    public function test_admin_role_gets_403(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $admin->assignRole('admin');

        $this->actingAs($admin)->get(route('admin.kyc-api-clients.index'))->assertForbidden();
        $this->actingAs($admin)->post(route('admin.kyc-api-clients.store'), ['name' => 'X', 'allowed_ips' => '10.1.1.1'])->assertForbidden();
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_super_admin_lists_clients(): void
    {
        $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))
            ->assertOk()
            ->assertSee('KYC portal')
            ->assertSee($this->kycIp)
            ->assertDontSee($this->kycSecret)
            ->assertDontSee(hash('sha256', $this->kycToken));
    }

    public function test_store_shows_secrets_once(): void
    {
        $page = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'Second portal', 'allowed_ips' => "10.1.1.1\n10.1.1.2, 10.1.1.1"])
            ->assertOk()->getContent();

        $token = self::line($page, 'BILLING_API_TOKEN');
        $secret = self::line($page, 'BILLING_API_SIGNING_SECRET');
        $this->assertNotNull($token);
        $this->assertSame(48, strlen($token));
        $this->assertSame(64, strlen((string) $secret));

        $client = KycApiClient::findActiveByToken($token);
        $this->assertSame('Second portal', $client?->name);
        $this->assertSame(['10.1.1.1', '10.1.1.2'], $client->allowed_ips);
        $this->assertSame($secret, $client->signing_secret);
        $this->assertSame($this->admin->id, $client->created_by);

        $again = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->getContent();
        $this->assertStringNotContainsString($token, $again);
        $this->assertStringNotContainsString($secret, $again);
    }

    public function test_store_rejects_invalid_ip_and_empty_list(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'Bad', 'allowed_ips' => '10.1.1.1, 300.1.1.1'])
            ->assertSessionHasErrors('allowed_ips');
        $this->actingAs($this->admin)
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'Bad', 'allowed_ips' => ' , '])
            ->assertSessionHasErrors('allowed_ips');
        $this->actingAs($this->admin)
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'KYC portal', 'allowed_ips' => '10.1.1.1'])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, KycApiClient::count());
    }

    public function test_update_changes_name_and_ips(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.kyc-api-clients.update', $this->kycClient), ['name' => 'Renamed', 'allowed_ips' => '10.2.2.2'])
            ->assertRedirect(route('admin.kyc-api-clients.index'));

        $this->assertSame('Renamed', $this->kycClient->fresh()->name);
        $this->assertSame(['10.2.2.2'], $this->kycClient->fresh()->allowed_ips);
        $this->probe(1)->assertStatus(403); // old IP no longer allowed
    }

    public function test_rotate_secret_old_secret_fails_at_gate(): void
    {
        $this->probe(1)->assertOk();

        $page = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.rotate-secret', $this->kycClient))->getContent();
        $new = self::line($page, 'BILLING_API_SIGNING_SECRET');
        $this->assertSame(64, strlen((string) $new));
        $this->assertNull(self::line($page, 'BILLING_API_TOKEN'));

        $this->assertSame(401, $this->probe(2)->status());
        $this->kycSecret = $new;
        $this->probe(3)->assertOk();
    }

    public function test_rotate_token_old_token_fails_at_gate(): void
    {
        $page = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.rotate-token', $this->kycClient))->getContent();
        $new = self::line($page, 'BILLING_API_TOKEN');
        $this->assertSame(48, strlen((string) $new));
        $this->assertNull(self::line($page, 'BILLING_API_SIGNING_SECRET'));

        $this->assertSame(401, $this->probe(1)->status());
        $this->kycToken = $new;
        $this->probe(2)->assertOk();
    }

    public function test_toggle_disables_and_enables(): void
    {
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.toggle', $this->kycClient))->assertRedirect();
        $this->assertFalse($this->kycClient->fresh()->is_active);
        $this->probe(1)->assertStatus(503); // the only API user is off → API not available

        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.toggle', $this->kycClient))->assertRedirect();
        $this->assertTrue($this->kycClient->fresh()->is_active);
        $this->probe(2)->assertOk();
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

    public function test_audit_rows_contain_no_secrets(): void
    {
        $page = $this->actingAs($this->admin)->followingRedirects()
            ->post(route('admin.kyc-api-clients.store'), ['name' => 'Second portal', 'allowed_ips' => '10.1.1.1'])->getContent();
        $token = self::line($page, 'BILLING_API_TOKEN');
        $secret = self::line($page, 'BILLING_API_SIGNING_SECRET');
        $second = KycApiClient::where('name', 'Second portal')->sole();
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.rotate-secret', $second));
        $this->actingAs($this->admin)->post(route('admin.kyc-api-clients.rotate-token', $second));
        $second->refresh();

        $rows = AuditLog::where('action', 'like', 'kyc_api_client.%')->get();
        $this->assertGreaterThanOrEqual(3, $rows->count());
        $dump = $rows->map(fn ($r) => json_encode([$r->old_values, $r->new_values]))->implode("\n");
        foreach ([$token, $secret, $second->signing_secret, $second->token_sha256, hash('sha256', (string) $token)] as $needle) {
            $this->assertStringNotContainsString((string) $needle, $dump);
        }
    }

    public function test_ipv6_saved_in_canonical_form_passes_gate(): void
    {
        $this->actingAs($this->admin)
            ->put(route('admin.kyc-api-clients.update', $this->kycClient), ['name' => 'KYC portal', 'allowed_ips' => "2001:DB8:0:0::1\n2001:db8::1"])
            ->assertSessionHasNoErrors();
        $this->assertSame(['2001:db8::1'], $this->kycClient->fresh()->allowed_ips);

        $this->kycIp = '2001:db8::1';
        $this->probe(1)->assertOk();
    }

    public function test_sidebar_lists_kyc_api_users_under_admin_management(): void
    {
        $html = $this->actingAs($this->admin)->get(route('admin.kyc-api-clients.index'))->assertOk()->getContent();

        $group = substr($html, strpos($html, 'Admin Management'), 3000);
        $this->assertStringContainsString('>KYC API Users</a>', $group);
        $this->assertMatchesRegularExpression(
            '#href="' . preg_quote(route('admin.kyc-api-clients.index'), '#') . '" class="nav-child active">KYC API Users#',
            $group
        );
    }
}
