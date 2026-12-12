<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Services\KycApi\JwtCodec;
use App\Services\KycApi\KycApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KycApiTokensTest extends TestCase
{
    use RefreshDatabase;

    private KycApiClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = KycApiClient::create([
            'name' => 'KYC portal', 'username' => 'kyc_portal', 'password' => 'correct-horse-battery', 'allowed_ips' => ['10.0.0.1'],
        ]);
    }

    private function tokens(): KycApiTokens
    {
        return app(KycApiTokens::class);
    }

    /** Re-sign custom claims with the real key, to test claim checks in isolation. */
    private function forge(array $override): string
    {
        $claims = JwtCodec::decode($this->tokens()->issue($this->client)['access_token'], KycApiTokens::key());

        return JwtCodec::encode(array_merge($claims, $override), KycApiTokens::key());
    }

    public function test_issue_and_verify(): void
    {
        $out = $this->tokens()->issue($this->client);

        $this->assertSame('Bearer', $out['token_type']);
        $this->assertSame(900, $out['expires_in']);
        $claims = JwtCodec::decode($out['access_token'], KycApiTokens::key());
        $this->assertSame($this->client->id, $claims['sub']);
        $this->assertSame('kyc-api', $claims['aud']);
        $this->assertSame(1, $claims['ver']);
        $this->assertSame($claims['iat'] + 900, $claims['exp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $claims['jti']);
        $this->assertSame($this->client->id, $this->tokens()->verify($out['access_token'])?->id);
    }

    public function test_expired_rejected(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        $this->travel(900 + 31)->seconds();
        $this->assertNull($this->tokens()->verify($jwt));
    }

    public function test_within_leeway_accepted(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        $this->travel(925)->seconds();
        $this->assertNotNull($this->tokens()->verify($jwt));
    }

    public function test_issued_in_future_rejected(): void
    {
        $this->assertNull($this->tokens()->verify($this->forge(['iat' => now()->getTimestamp() + 120, 'exp' => now()->getTimestamp() + 1000])));
    }

    public function test_wrong_audience_rejected(): void
    {
        $this->assertNull($this->tokens()->verify($this->forge(['aud' => 'other'])));
    }

    public function test_wrong_issuer_rejected(): void
    {
        $this->assertNull($this->tokens()->verify($this->forge(['iss' => 'https://evil.example'])));
    }

    public function test_missing_claims_rejected(): void
    {
        foreach (['sub', 'ver', 'exp', 'iat'] as $k) {
            $claims = JwtCodec::decode($this->tokens()->issue($this->client)['access_token'], KycApiTokens::key());
            unset($claims[$k]);
            $this->assertNull($this->tokens()->verify(JwtCodec::encode($claims, KycApiTokens::key())), $k);
        }
    }

    public function test_old_version_rejected_after_revoke(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        $this->client->revokeTokens();
        $this->assertNull($this->tokens()->verify($jwt));
        $this->assertNotNull($this->tokens()->verify($this->tokens()->issue($this->client->fresh())['access_token']));
    }

    public function test_disabled_client_rejected(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        $this->client->update(['is_active' => false]);
        $this->assertNull($this->tokens()->verify($jwt));
    }

    public function test_deleted_client_rejected(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        $this->client->delete();
        $this->assertNull($this->tokens()->verify($jwt));
    }

    public function test_key_depends_on_app_key(): void
    {
        $jwt = $this->tokens()->issue($this->client)['access_token'];
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->assertNull($this->tokens()->verify($jwt));
    }
}
