<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Admin client list: Account shows name + SIP account (+N more when several);
 * a client under the super admin shows a muted "Direct Client / No reseller".
 */
class ClientListColumnsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
        $this->admin = User::factory()->create(['role' => 'super_admin']);
        $this->admin->assignRole('super_admin');
    }

    private function client(array $attrs): User
    {
        $u = User::factory()->create(['role' => 'client'] + $attrs);
        $u->assignRole('client');

        return $u;
    }

    private function clientList(): string
    {
        return $this->actingAs($this->admin)->get(route('admin.users.index', ['role' => 'client']))->assertOk()->getContent();
    }

    private function sip(User $u, string $username): void
    {
        \App\Models\SipAccount::factory()->create(['user_id' => $u->id, 'username' => $username]);
    }

    public function test_account_shows_name_and_its_sip_account(): void
    {
        $c = $this->client(['parent_id' => $this->admin->id, 'name' => 'Md. Test Name', 'phone' => '01359877620']);
        $this->sip($c, '09603215218');

        $html = $this->clientList();
        $this->assertMatchesRegularExpression('#>Md\. Test Name</p>\s*<p[^>]*>\s*<span[^>]*>09603215218</span>\s*</p>#', $html);
        $this->assertStringNotContainsString('01359877620', $html);
        $this->assertStringNotContainsString('more</span>', $html);
    }

    public function test_several_sip_accounts_show_the_first_and_a_more_chip_listing_all(): void
    {
        $c = $this->client(['parent_id' => $this->admin->id, 'name' => 'Multi Sip']);
        foreach (['09603100102', '09603100100', '09603100101'] as $n) {
            $this->sip($c, $n);
        }

        $html = $this->clientList();
        $this->assertMatchesRegularExpression('#>Multi Sip</p>\s*<p[^>]*>\s*<span[^>]*>09603100100</span>\s*<span[^>]*title="09603100100, 09603100101, 09603100102"[^>]*>\+2 more</span>#', $html);
    }

    public function test_client_without_sip_account_says_so_muted(): void
    {
        $this->client(['parent_id' => $this->admin->id, 'name' => 'No Sip']);

        $this->assertMatchesRegularExpression('#>No Sip</p>\s*<p[^>]*text-gray-300[^>]*>No SIP account</p>#', $this->clientList());
    }

    public function test_direct_client_shows_muted_direct_client_and_no_reseller(): void
    {
        $this->client(['parent_id' => $this->admin->id]);

        $html = $this->clientList();
        // Muted grey, not the indigo used for links: there is no reseller to open.
        // Plain muted text: no dot, which would read like the Status column's bullets.
        $this->assertMatchesRegularExpression('#<p class="[^"]*text-gray-400[^"]*"[^>]*>Direct Client</p>\s*<p[^>]*>No reseller</p>#', $html);
        $this->assertStringNotContainsString('Direct Account', $html);
    }

    public function test_reseller_client_still_shows_its_reseller(): void
    {
        $reseller = User::factory()->create(['role' => 'reseller', 'name' => 'Dynamic Solution', 'parent_id' => null]);
        $reseller->assignRole('reseller');
        $this->client(['parent_id' => $reseller->id]);

        $html = $this->clientList();
        $this->assertStringContainsString('Dynamic Solution', $html);
        $this->assertStringNotContainsString('No reseller', $html);
    }
}
