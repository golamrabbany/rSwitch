<?php

namespace Tests\Concerns;

use App\Models\KycApiClient;
use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\KycApi\KycApiTokens;
use Illuminate\Testing\TestResponse;

/**
 * Sends requests to /api/kyc/* the way the KYC portal does: from the API user's IP, with
 * Authorization: Bearer <JWT>. The JWT is issued directly (the login endpoint has its own tests).
 */
trait SignsKycApiRequests
{
    protected string $kycIp = '10.9.9.9';
    protected string $kycUsername = 'kyc_portal';
    protected string $kycPassword = 'correct-horse-battery';
    protected ?KycApiClient $kycClient = null;

    /** Make the API ready (an active API user, switch on, parent reseller, rate group). Returns the parent. */
    protected function configureKycApi(array $overrides = []): User
    {
        SystemSetting::seedDefaults();
        $parent = $overrides['parent'] ?? User::factory()->reseller()->create(['status' => 'active', 'currency' => 'BDT']);

        $this->kycClient = KycApiClient::create([
            'name'        => 'KYC portal',
            'username'    => $this->kycUsername,
            'password'    => $this->kycPassword,
            'allowed_ips' => [$this->kycIp],
        ]);
        SystemSetting::set('kyc_api_enabled', '1');
        SystemSetting::set('kyc_api_parent_id', (string) $parent->id);
        SystemSetting::set('kyc_api_rate_group_id', (string) ($overrides['rate_group_id'] ?? RateGroup::factory()->create()->id));

        foreach (['channels_per_sip', 'max_sip_per_customer', 'signup_balance', 'codecs'] as $k) {
            if (array_key_exists($k, $overrides)) {
                SystemSetting::set("kyc_api_{$k}", (string) $overrides[$k]);
            }
        }

        return $parent;
    }

    /** A fresh access token for the given (default: the configured) API user. */
    protected function kycJwt(?KycApiClient $client = null): string
    {
        return app(KycApiTokens::class)->issue(($client ?? $this->kycClient)->fresh())['access_token'];
    }

    protected function kycCall(
        string $method,
        string $uri,
        ?array $payload = null,
        array $headers = [],
        int $jsonFlags = 0,
    ): TestResponse {
        $body = $payload === null ? '' : json_encode($payload, $jsonFlags);

        $headers = array_merge([
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ], $headers);
        if (! array_key_exists('Authorization', $headers)) {
            $headers['Authorization'] = 'Bearer ' . $this->kycJwt();
        }

        $server = ['REMOTE_ADDR' => $this->kycIp];
        foreach ($headers as $name => $value) {
            if ($value === null) {
                continue;
            }
            $key = strtoupper(str_replace('-', '_', $name));
            $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
        }

        return $this->call($method, $uri, [], [], [], $server, $body);
    }
}
