<?php

use App\Services\KycApi\KycApiSettings;

/*
| KYC portal provisioning API (/api/kyc/*). Secrets and the IP allowlist live here (.env) on
| purpose: they are not editable from the web UI. Business rules (reseller, rate group, channels,
| SIP cap, signup balance, codecs) are System Settings, group "kyc_api".
| Generate values with: php artisan kyc-api:credentials
*/
return [
    // SHA-256 of the bearer token. The token itself is never stored on rSwitch.
    'token_sha256'   => env('KYC_API_TOKEN_SHA256'),
    // HMAC key for X-KYC-Signature, shared with the KYC portal.
    'signing_secret' => env('KYC_API_SIGNING_SECRET'),
    // Comma-separated exact IPs of the KYC server.
    'allowed_ips'    => KycApiSettings::parseIpList(env('KYC_API_ALLOWED_IPS')),

    'max_clock_skew_seconds'      => 300,
    'replay_ttl_seconds'          => 600,
    'idempotency_ttl_hours'       => 24,
    'in_progress_stale_minutes'   => 10,
    'next_number_search_cap'      => 10000,
    // Seconds to wait for another approval of the same NID to finish.
    'nid_lock_seconds'            => 10,
];
