<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Clients may have no email (11,000 RG clients, 8 Dec 2026). The email boxes
 * then show the hint email@companyname.com instead of a value.
 */
class ClientEmailPlaceholderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['super_admin', 'admin', 'recharge_admin', 'reseller', 'client'] as $r) {
            Role::create(['name' => $r]);
        }
    }

    private function user(string $role, array $attrs = []): User
    {
        $u = User::factory()->create(['role' => $role] + $attrs);
        $u->assignRole($role);

        return $u;
    }

    private function assertEmptyEmailBoxWithHint(string $html): void
    {
        $this->assertMatchesRegularExpression(
            '#<input type="email" name="email" value=""[^>]*placeholder="email@companyname\.com"#',
            $html,
        );
    }

    public function test_admin_edit_of_client_without_email_shows_hint(): void
    {
        $reseller = $this->user('reseller');
        $client = $this->user('client', ['parent_id' => $reseller->id, 'email' => null]);

        $html = $this->actingAs($this->user('super_admin'))
            ->get(route('admin.users.edit', $client))->assertOk()->getContent();

        $this->assertEmptyEmailBoxWithHint($html);
    }

    public function test_admin_create_shows_hint(): void
    {
        $html = $this->actingAs($this->user('super_admin'))
            ->get(route('admin.users.create'))->assertOk()->getContent();

        $this->assertEmptyEmailBoxWithHint($html);
    }

    public function test_reseller_create_and_edit_show_hint(): void
    {
        $reseller = $this->user('reseller', ['kyc_status' => 'approved']);
        $client = $this->user('client', ['parent_id' => $reseller->id, 'email' => null]);

        foreach ([route('reseller.clients.create'), route('reseller.clients.edit', $client)] as $url) {
            $this->assertEmptyEmailBoxWithHint($this->actingAs($reseller)->get($url)->assertOk()->getContent());
        }
    }
}
