<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Admin client list: Account shows name + phone (most clients have no email);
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

    public function test_account_shows_name_and_phone(): void
    {
        $this->client(['parent_id' => $this->admin->id, 'name' => 'Md. Test Name', 'phone' => '01359877620', 'email' => null]);

        $this->assertMatchesRegularExpression('#>Md\. Test Name</p>\s*<p[^>]*>01359877620</p>#', $this->clientList());
    }

    public function test_account_without_phone_falls_back_to_email(): void
    {
        $this->client(['parent_id' => $this->admin->id, 'name' => 'No Phone', 'phone' => null, 'email' => 'np@example.test']);

        $this->assertMatchesRegularExpression('#>No Phone</p>\s*<p[^>]*>np@example\.test</p>#', $this->clientList());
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
