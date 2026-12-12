<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Models\SystemSetting;
use App\Services\KycApi\JwtCodec;
use App\Services\KycApi\KycApiTokens;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycApiMiddlewareTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    private const PROBE = '/api/kyc/_probe';

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['kyc.api'])->match(['GET', 'POST'], self::PROBE, fn () => response()->json([
            'ok'     => true,
            'client' => request()->attributes->get('kyc_api_client')?->id,
        ]));
        $this->configureKycApi();
    }

    private function assertUnauthorized($response): void
    {
        $response->assertStatus(401);
        $this->assertSame('{"message":"Unauthorized."}', $response->getContent());
    }

    private function bearer(string $jwt): array
    {
        return ['Authorization' => 'Bearer ' . $jwt];
    }

    private function secondClient(string $ip = '10.8.8.8'): KycApiClient
    {
        return KycApiClient::create(['name' => 'Second', 'username' => 'second', 'password' => 'another-long-password', 'allowed_ips' => [$ip]]);
    }

    public function test_valid_get_with_query_passes(): void
    {
        $this->kycCall('GET', self::PROBE . '?from=09603000001')->assertOk()->assertJson(['ok' => true]);
    }

    public function test_valid_post_passes(): void
    {
        $this->kycCall('POST', self::PROBE, ['a' => 1])->assertOk();
    }

    public function test_unescaped_bangla_body_passes(): void
    {
        $this->kycCall('POST', self::PROBE, ['full_name' => 'মোঃ রহিম'], jsonFlags: JSON_UNESCAPED_UNICODE)->assertOk();
    }

    public function test_same_token_works_for_many_calls(): void
    {
        $jwt = $this->kycJwt();
        $this->kycCall('POST', self::PROBE, ['a' => 1], $this->bearer($jwt))->assertOk();
        $this->kycCall('POST', self::PROBE, ['a' => 1], $this->bearer($jwt))->assertOk();
    }

    public function test_503_when_not_ready(): void
    {
        SystemSetting::set('kyc_api_enabled', '0');
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(503);
        $this->assertSame('{"message":"KYC API is not available."}', $r->getContent());
    }

    public function test_403_from_other_ip(): void
    {
        $this->kycIp = '10.0.0.1';
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(403);
        $this->assertSame('{"message":"Forbidden."}', $r->getContent());
    }

    public function test_401_missing_bearer(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: ['Authorization' => null]));
    }

    public function test_401_garbage_bearer(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer('not.a.jwt')));
    }

    public function test_401_expired_bearer(): void
    {
        $jwt = $this->kycJwt();
        $this->travel(KycApiTokens::TTL_SECONDS + 31)->seconds();
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer($jwt)));
    }

    public function test_401_token_signed_with_other_key(): void
    {
        $claims = JwtCodec::decode($this->kycJwt(), KycApiTokens::key());
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer(JwtCodec::encode($claims, 'guessed-key'))));
    }

    public function test_401_jwt_after_password_change(): void
    {
        $jwt = $this->kycJwt();
        $this->kycClient->update(['password' => 'brand-new-password']);
        $this->kycClient->revokeTokens();
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer($jwt)));
    }

    public function test_401_jwt_of_disabled_client(): void
    {
        $jwt = $this->kycJwt();
        $this->kycClient->update(['is_active' => false]);
        $this->secondClient($this->kycIp); // keeps the API ready and the IP allowed: isolates the token check
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer($jwt)));
    }

    public function test_401_jwt_of_deleted_client(): void
    {
        $jwt = $this->kycJwt();
        $this->secondClient($this->kycIp);
        $this->kycClient->delete();
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: $this->bearer($jwt)));
    }

    public function test_403_valid_jwt_from_ip_of_another_client(): void
    {
        $this->secondClient('10.8.8.8');
        $this->kycIp = '10.8.8.8';
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(403);
        $this->assertSame('{"message":"Forbidden."}', $r->getContent());
    }

    public function test_each_client_gets_its_own_identity(): void
    {
        $b = $this->secondClient('10.8.8.8');
        $this->kycIp = '10.8.8.8';
        $this->kycCall('GET', self::PROBE, headers: $this->bearer($this->kycJwt($b)))->assertOk()->assertJson(['client' => $b->id]);
    }

    public function test_client_attached_and_last_used(): void
    {
        $this->assertNull($this->kycClient->fresh()->last_used_at);
        $this->kycCall('GET', self::PROBE)->assertOk()->assertJson(['client' => $this->kycClient->id]);
        $this->assertNotNull($this->kycClient->fresh()->last_used_at);
        $this->assertSame($this->kycIp, $this->kycClient->fresh()->last_used_ip);
    }

    public function test_rejected_call_does_not_touch_last_used(): void
    {
        $this->kycCall('GET', self::PROBE, headers: $this->bearer('bad'))->assertStatus(401);
        $this->assertNull($this->kycClient->fresh()->last_used_at);
    }

    public function test_old_signature_headers_are_ignored(): void
    {
        $this->kycCall('GET', self::PROBE, headers: ['X-KYC-Timestamp' => '1', 'X-KYC-Signature' => 'junk'])->assertOk();
    }
}
