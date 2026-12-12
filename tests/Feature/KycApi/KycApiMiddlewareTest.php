<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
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

    private function secondClient(string $ip = '10.8.8.8'): KycApiClient
    {
        return KycApiClient::create([
            'name'           => 'Second portal',
            'token_sha256'   => hash('sha256', 'token-b'),
            'signing_secret' => 'secret-b',
            'allowed_ips'    => [$ip],
        ]);
    }

    public function test_401_token_of_disabled_client(): void
    {
        $this->kycClient->update(['is_active' => false]);
        // Still "ready" thanks to another active client, so this isolates the token check.
        $this->secondClient($this->kycIp);
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE));
    }

    public function test_403_valid_token_from_ip_of_another_client(): void
    {
        $this->secondClient('10.8.8.8');
        $this->kycIp = '10.8.8.8'; // B's IP, A's token + A's secret
        $r = $this->kycCall('GET', self::PROBE);
        $r->assertStatus(403);
        $this->assertSame('{"message":"Forbidden."}', $r->getContent());
    }

    public function test_two_clients_each_sign_with_own_secret(): void
    {
        $b = $this->secondClient('10.8.8.8');
        $this->kycIp = '10.8.8.8';
        $this->kycToken = 'token-b';

        $this->kycSecret = 'secret-b';
        $this->kycCall('GET', self::PROBE . '?n=1')->assertOk()->assertJson(['client' => $b->id]);

        $this->kycSecret = 'test-secret'; // A's secret with B's token
        $this->assertUnauthorized($this->kycCall('GET', self::PROBE . '?n=2'));
    }

    public function test_pass_sets_last_used(): void
    {
        $this->assertNull($this->kycClient->fresh()->last_used_at);
        $this->kycCall('GET', self::PROBE)->assertOk();
        $this->assertNotNull($this->kycClient->fresh()->last_used_at);
        $this->assertSame($this->kycIp, $this->kycClient->fresh()->last_used_ip);
    }

    public function test_client_attached_to_request(): void
    {
        $this->kycCall('GET', self::PROBE)->assertOk()->assertJson(['client' => $this->kycClient->id]);
    }

    public function test_rejected_call_does_not_touch_last_used(): void
    {
        $this->kycCall('GET', self::PROBE, headers: ['X-KYC-Signature' => 'bad'])->assertStatus(401);
        $this->assertNull($this->kycClient->fresh()->last_used_at);
    }
}
