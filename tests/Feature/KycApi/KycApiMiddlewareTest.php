<?php

namespace Tests\Feature\KycApi;

use App\Models\SystemSetting;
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
        Route::middleware(['kyc.api'])->match(['GET', 'POST'], self::PROBE, fn () => response()->json(['ok' => true]));
        $this->configureKycApi();
    }

    private function assertUnauthorized($response): void
    {
        $response->assertStatus(401);
        $this->assertSame('{"message":"Unauthorized."}', $response->getContent());
    }

    public function test_known_vector_matches_kyc_formula(): void
    {
        $this->assertSame(
            'c7473ab211922c65aec16d3659ccf400487045c84c3fbd680aea9b6297a7129a',
            self::kycSignature('test-secret', 'POST', '/api/kyc/accounts', '1700000000', '{"a":1}')
        );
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

    public function test_503_when_not_ready(): void
    {
        SystemSetting::set('kyc_api_enabled', '0');
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(503);
        $this->assertSame('{"message":"KYC API is not available."}', $r->getContent());
    }

    public function test_403_from_other_ip(): void
    {
        $this->kycIp = '10.0.0.1'; // request comes from here; allowlist still holds 10.9.9.9
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(403);
        $this->assertSame('{"message":"Forbidden."}', $r->getContent());
    }

    public function test_401_wrong_token(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: ['Authorization' => 'Bearer nope']));
    }

    public function test_401_missing_token(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: ['Authorization' => null]));
    }

    public function test_401_missing_signature(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: ['X-KYC-Signature' => null]));
    }

    public function test_401_tampered_body(): void
    {
        $this->assertUnauthorized($this->kycCall('POST', self::PROBE, ['a' => 2], signBody: '{"a":1}'));
    }

    public function test_401_tampered_query(): void
    {
        $ts = (string) time();
        $sig = self::kycSignature($this->kycSecret, 'GET', self::PROBE . '?from=1', $ts, '');
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE . '?from=2', headers: ['X-KYC-Timestamp' => $ts, 'X-KYC-Signature' => $sig]));
    }

    public function test_401_timestamp_too_old(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, timestamp: time() - 301));
    }

    public function test_401_timestamp_in_future(): void
    {
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, timestamp: time() + 301));
    }

    public function test_401_non_numeric_timestamp(): void
    {
        $ts = 'abc';
        $sig = self::kycSignature($this->kycSecret, 'GET', self::PROBE, $ts, '');
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE, headers: ['X-KYC-Timestamp' => $ts, 'X-KYC-Signature' => $sig]));
    }

    public function test_401_replayed_request(): void
    {
        $ts = time();
        $this->kycCall('POST', self::PROBE, ['a' => 1], timestamp: $ts)->assertOk();
        $this->assertUnauthorized($this->kycCall('POST', self::PROBE, ['a' => 1], timestamp: $ts));
    }
}
