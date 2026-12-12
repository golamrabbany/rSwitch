<?php

namespace Tests\Feature\KycApi;

use App\Models\KycApiClient;
use App\Models\SystemSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SignsKycApiRequests;
use Tests\TestCase;

class KycAuthTokenTest extends TestCase
{
    use RefreshDatabase, SignsKycApiRequests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureKycApi();
        RateLimiter::clear('kyc-api-login');
    }

    private function login(?array $body = null, ?string $ip = null): TestResponse
    {
        $body ??= ['username' => $this->kycUsername, 'password' => $this->kycPassword];

        return $this->call('POST', '/api/kyc/auth/token', [], [], [], [
            'REMOTE_ADDR'  => $ip ?? $this->kycIp,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT'  => 'application/json',
        ], json_encode($body));
    }

    public function test_login_returns_bearer_jwt_valid_for_api(): void
    {
        $r = $this->login()->assertOk()->assertJsonStructure(['access_token', 'token_type', 'expires_in']);
        $this->assertSame('Bearer', $r->json('token_type'));
        $this->assertSame(900, $r->json('expires_in'));

        $this->kycCall('GET', '/api/kyc/numbers/09603000001', headers: ['Authorization' => 'Bearer ' . $r->json('access_token')])
            ->assertOk();
    }

    public function test_username_is_case_insensitive(): void
    {
        $this->login(['username' => 'KYC_Portal', 'password' => $this->kycPassword])->assertOk();
    }

    public function test_wrong_password_unknown_user_disabled_user_identical_401(): void
    {
        KycApiClient::create(['name' => 'Off', 'username' => 'off_user', 'password' => 'off-user-password', 'allowed_ips' => [$this->kycIp], 'is_active' => false]);
        KycApiClient::create(['name' => 'No pw', 'username' => 'no_password', 'password' => null, 'allowed_ips' => [$this->kycIp]]);

        foreach ([
            ['username' => $this->kycUsername, 'password' => 'wrong-password'],
            ['username' => 'nobody', 'password' => $this->kycPassword],
            ['username' => 'off_user', 'password' => 'off-user-password'],
            ['username' => 'no_password', 'password' => ''],
        ] as $body) {
            $r = $this->login($body);
            $r->assertStatus(401);
            $this->assertSame('{"message":"Unauthorized."}', $r->getContent(), json_encode($body));
        }
    }

    public function test_missing_or_non_string_fields_401(): void
    {
        foreach ([[], ['username' => $this->kycUsername], ['password' => $this->kycPassword], ['username' => ['x'], 'password' => $this->kycPassword]] as $body) {
            $this->login($body)->assertStatus(401);
        }
    }

    public function test_right_password_wrong_ip_403(): void
    {
        KycApiClient::create(['name' => 'Other', 'username' => 'other', 'password' => 'other-password-1', 'allowed_ips' => ['10.8.8.8']]);
        $r = $this->login(null, '10.8.8.8');
        $r->assertStatus(403);
        $this->assertSame('{"message":"Forbidden."}', $r->getContent());
    }

    public function test_ip_on_no_user_403_before_credentials(): void
    {
        $this->login(['username' => 'x', 'password' => 'y'], '10.0.0.99')->assertStatus(403);
    }

    public function test_503_when_not_ready(): void
    {
        SystemSetting::set('kyc_api_enabled', '0');
        $this->login()->assertStatus(503);
    }

    public function test_login_throttled_after_10_per_minute(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->login(['username' => $this->kycUsername, 'password' => 'wrong-' . $i])->assertStatus(401);
        }
        $this->login()->assertStatus(429);
    }

    public function test_throttle_also_per_username_across_ips(): void
    {
        KycApiClient::query()->update(['allowed_ips' => [$this->kycIp, '10.7.7.7']]);
        for ($i = 0; $i < 10; $i++) {
            $this->login(['username' => $this->kycUsername, 'password' => 'wrong-' . $i], $i % 2 ? '10.7.7.7' : $this->kycIp);
        }
        $this->login(null, '10.7.7.7')->assertStatus(429);
    }

    public function test_password_not_logged(): void
    {
        Log::spy();
        $this->login(['username' => $this->kycUsername, 'password' => 'the-wrong-password-xyz'])->assertStatus(401);

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            return $message === 'kyc_api.login_rejected'
                && ! str_contains(json_encode($context), 'the-wrong-password-xyz');
        });
    }

    public function test_outsider_cannot_lock_out_a_username(): void
    {
        // Someone on a non-whitelisted IP hammers the login with the real username...
        for ($i = 0; $i < 15; $i++) {
            $this->assertContains($this->login(['username' => $this->kycUsername, 'password' => 'guess-' . $i], '198.51.100.7')->status(), [403, 429]);
        }
        // ...the KYC server can still log in.
        $this->login()->assertOk();
    }
}
