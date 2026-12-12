<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KycApiClientModelTest extends TestCase
{
    use RefreshDatabase;

    private function make(string $username = 'kyc_portal', array $ips = ['10.0.0.1'], ?string $password = 'correct-horse-battery'): KycApiClient
    {
        return KycApiClient::create(['name' => ucfirst($username), 'username' => $username, 'password' => $password, 'allowed_ips' => $ips]);
    }

    public function test_username_unique_and_password_hashed(): void
    {
        $c = $this->make();

        $raw = DB::table('kyc_api_clients')->where('id', $c->id)->value('password');
        $this->assertNotSame('correct-horse-battery', $raw);
        $this->assertTrue(password_get_info($raw)['algo'] !== null);
        $this->assertTrue($c->fresh()->checkPassword('correct-horse-battery'));
        $this->assertFalse($c->fresh()->checkPassword('wrong'));
        $this->assertSame(1, $c->fresh()->token_version);

        $this->expectException(QueryException::class);
        $this->make('kyc_portal');
    }

    public function test_no_password_never_checks(): void
    {
        $c = $this->make(password: null);
        $this->assertFalse($c->fresh()->checkPassword(''));
        $this->assertFalse($c->fresh()->checkPassword('anything'));
    }

    public function test_find_active_by_username_ignores_disabled(): void
    {
        $c = $this->make();
        $this->assertSame($c->id, KycApiClient::findActiveByUsername('kyc_portal')?->id);
        $this->assertNull(KycApiClient::findActiveByUsername('nobody'));
        $this->assertNull(KycApiClient::findActiveByUsername(''));
        $c->update(['is_active' => false]);
        $this->assertNull(KycApiClient::findActiveByUsername('kyc_portal'));
    }

    public function test_revoke_tokens_bumps_version(): void
    {
        $c = $this->make();
        $c->revokeTokens();
        $c->revokeTokens();
        $this->assertSame(3, $c->fresh()->token_version);
    }

    public function test_allows_ip_exact_match_only(): void
    {
        $c = $this->make();
        $this->assertTrue($c->allowsIp('10.0.0.1'));
        $this->assertFalse($c->allowsIp('10.0.0.10'));
        $this->assertFalse($c->allowsIp(''));
    }

    public function test_any_active_allows_only_counts_active_clients(): void
    {
        $a = $this->make('a_portal', ['10.0.0.1']);
        $this->make('b_portal', ['10.0.0.2']);

        $this->assertTrue(KycApiClient::anyActiveAllows('10.0.0.1'));
        $this->assertTrue(KycApiClient::anyActiveAllows('10.0.0.2'));
        $this->assertFalse(KycApiClient::anyActiveAllows('10.0.0.3'));
        $a->update(['is_active' => false]);
        $this->assertFalse(KycApiClient::anyActiveAllows('10.0.0.1'));
    }

    public function test_ipv6_matches_in_any_written_form(): void
    {
        $c = $this->make(ips: ['2001:DB8:0:0::1']);
        $this->assertSame(['2001:db8::1'], $c->fresh()->allowed_ips);
        $this->assertTrue($c->fresh()->allowsIp('2001:0db8:0000:0000:0000:0000:0000:0001'));
        $this->assertTrue(KycApiClient::anyActiveAllows('2001:db8::1'));
    }

    public function test_touch_used_writes_at_most_once_a_minute(): void
    {
        $c = $this->make();
        $c->touchUsed('10.0.0.1');
        $first = $c->fresh()->last_used_at;
        $this->assertNotNull($first);

        $this->travel(30)->seconds();
        $c->fresh()->touchUsed('10.0.0.1');
        $this->assertEquals($first, $c->fresh()->last_used_at);

        $this->travel(31)->seconds();
        $c->fresh()->touchUsed('10.0.0.1');
        $this->assertTrue($c->fresh()->last_used_at->gt($first));
    }

    public function test_password_not_in_to_array(): void
    {
        $this->assertArrayNotHasKey('password', $this->make()->fresh()->toArray());
    }
}
