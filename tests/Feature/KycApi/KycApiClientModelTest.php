<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Services\KycApi\KycApiClientIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class KycApiClientModelTest extends TestCase
{
    use RefreshDatabase;

    private function issuer(): KycApiClientIssuer
    {
        return app(KycApiClientIssuer::class);
    }

    public function test_create_stores_hash_and_encrypted_secret(): void
    {
        [$client, $token, $secret] = $this->issuer()->create('KYC portal', ['10.0.0.1'], null);

        $this->assertSame(48, strlen($token));
        $this->assertSame(64, strlen($secret));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);

        $raw = DB::table('kyc_api_clients')->where('id', $client->id)->first();
        $this->assertSame(hash('sha256', $token), $raw->token_sha256);
        $this->assertNotSame($secret, $raw->signing_secret);
        $this->assertStringNotContainsString($secret, $raw->signing_secret);
        $this->assertSame($secret, $client->fresh()->signing_secret);
        $this->assertSame(['10.0.0.1'], $client->fresh()->allowed_ips);
        $this->assertTrue($client->fresh()->is_active);
    }

    public function test_find_active_by_token_ignores_disabled_and_unknown(): void
    {
        [$client, $token] = $this->issuer()->create('A', ['10.0.0.1'], null);

        $this->assertSame($client->id, KycApiClient::findActiveByToken($token)?->id);
        $this->assertNull(KycApiClient::findActiveByToken('nope'));
        $this->assertNull(KycApiClient::findActiveByToken(''));

        $client->update(['is_active' => false]);
        $this->assertNull(KycApiClient::findActiveByToken($token));
    }

    public function test_allows_ip_exact_match_only(): void
    {
        [$client] = $this->issuer()->create('A', ['10.0.0.1'], null);

        $this->assertTrue($client->allowsIp('10.0.0.1'));
        $this->assertFalse($client->allowsIp('10.0.0.10'));
        $this->assertFalse($client->allowsIp(''));
    }

    public function test_any_active_allows_only_counts_active_clients(): void
    {
        [$a] = $this->issuer()->create('A', ['10.0.0.1'], null);
        $this->issuer()->create('B', ['10.0.0.2'], null);

        $this->assertTrue(KycApiClient::anyActiveAllows('10.0.0.1'));
        $this->assertTrue(KycApiClient::anyActiveAllows('10.0.0.2'));
        $this->assertFalse(KycApiClient::anyActiveAllows('10.0.0.3'));

        $a->update(['is_active' => false]);
        $this->assertFalse(KycApiClient::anyActiveAllows('10.0.0.1'));
    }

    public function test_rotate_token_invalidates_old(): void
    {
        [$client, $old] = $this->issuer()->create('A', ['10.0.0.1'], null);
        $new = $this->issuer()->rotateToken($client);

        $this->assertNotSame($old, $new);
        $this->assertNull(KycApiClient::findActiveByToken($old));
        $this->assertSame($client->id, KycApiClient::findActiveByToken($new)?->id);
    }

    public function test_rotate_secret_changes_secret(): void
    {
        [$client, , $old] = $this->issuer()->create('A', ['10.0.0.1'], null);
        $new = $this->issuer()->rotateSecret($client);

        $this->assertNotSame($old, $new);
        $this->assertSame(64, strlen($new));
        $this->assertSame($new, $client->fresh()->signing_secret);
    }

    public function test_touch_used_writes_at_most_once_a_minute(): void
    {
        [$client] = $this->issuer()->create('A', ['10.0.0.1'], null);

        $client->touchUsed('10.0.0.1');
        $first = $client->fresh()->last_used_at;
        $this->assertNotNull($first);
        $this->assertSame('10.0.0.1', $client->fresh()->last_used_ip);

        $this->travel(30)->seconds();
        $client->fresh()->touchUsed('10.0.0.1');
        $this->assertEquals($first, $client->fresh()->last_used_at);

        $this->travel(31)->seconds();
        $client->fresh()->touchUsed('10.0.0.1');
        $this->assertTrue($client->fresh()->last_used_at->gt($first));
    }

    public function test_secret_and_hash_not_in_to_array(): void
    {
        [$client] = $this->issuer()->create('A', ['10.0.0.1'], null);
        $array = $client->fresh()->toArray();

        $this->assertArrayNotHasKey('signing_secret', $array);
        $this->assertArrayNotHasKey('token_sha256', $array);
    }

    public function test_env_block_contains_three_lines(): void
    {
        config(['app.url' => 'https://rswitch.example.test']);
        $block = KycApiClientIssuer::envBlock('tok', 'sec');

        $this->assertSame(
            "BILLING_API_URL=https://rswitch.example.test/api\nBILLING_API_TOKEN=tok\nBILLING_API_SIGNING_SECRET=sec",
            $block
        );
    }

    public function test_ipv6_matches_in_any_written_form(): void
    {
        [$client] = $this->issuer()->create('A', ['2001:DB8:0:0::1'], null);

        $this->assertSame(['2001:db8::1'], $client->fresh()->allowed_ips);
        $this->assertTrue($client->fresh()->allowsIp('2001:db8::1'));
        $this->assertTrue($client->fresh()->allowsIp('2001:0db8:0000:0000:0000:0000:0000:0001'));
        $this->assertTrue(KycApiClient::anyActiveAllows('2001:db8::1'));
    }
}
