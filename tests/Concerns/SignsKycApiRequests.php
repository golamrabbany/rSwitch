<?php

namespace Tests\Concerns;

use App\Models\KycApiClient;
use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Sends requests to /api/kyc/* exactly the way the KYC portal's BillingClient does:
 * bearer token + X-KYC-Timestamp + X-KYC-Signature over METHOD\nPATH?QUERY\nTS\nRAW_BODY.
 */
trait SignsKycApiRequests
{
    protected string $kycIp = '10.9.9.9';
    protected string $kycToken = 'test-token';
    protected string $kycSecret = 'test-secret';
    protected ?KycApiClient $kycClient = null;

    /** Make the API ready (an active API user, switch on, parent reseller, rate group). Returns the parent. */
    protected function configureKycApi(array $overrides = []): User
    {
        SystemSetting::seedDefaults();
        $parent = $overrides['parent'] ?? User::factory()->reseller()->create(['status' => 'active', 'currency' => 'BDT']);

        $this->kycClient = KycApiClient::create([
            'name'           => 'KYC portal',
            'token_sha256'   => hash('sha256', $this->kycToken),
            'signing_secret' => $this->kycSecret,
            'allowed_ips'    => [$this->kycIp],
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

    protected static function kycSignature(string $secret, string $method, string $pathAndQuery, string $timestamp, string $body): string
    {
        // Same rule as KYC's App\Services\Billing\BillingClient::signature()
        return hash_hmac('sha256', strtoupper($method) . "\n" . $pathAndQuery . "\n" . $timestamp . "\n" . $body, $secret);
    }

    protected function kycCall(
        string $method,
        string $uri,
        ?array $payload = null,
        array $headers = [],
        ?int $timestamp = null,
        int $jsonFlags = 0,
        ?string $signBody = null,
    ): TestResponse {
        $body = $payload === null ? '' : json_encode($payload, $jsonFlags);
        $ts = (string) ($timestamp ?? time());

        $headers = array_merge([
            'Authorization'   => 'Bearer ' . $this->kycToken,
            'Content-Type'    => 'application/json',
            'Accept'          => 'application/json',
            'X-KYC-Timestamp' => $ts,
            'X-KYC-Signature' => self::kycSignature($this->kycSecret, $method, $uri, $ts, $signBody ?? $body),
        ], $headers);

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
