<?php

use App\Services\KycApi\KycApiSettings;

/*
| KYC portal provisioning API (/api/kyc/*). Callers are API users managed in the admin panel
| (Admin -> KYC API users). Business rules (reseller, rate group, channels, SIP cap, signup
| balance, codecs) are System Settings, group "kyc_api".
*/
return [
    // Credentials from before API users existed. Read ONLY by `php artisan kyc-api:import-env-client`,
    // which turns them into the first API user; the gate never reads them.
    'legacy' => [
        'token_sha256'   => env('KYC_API_TOKEN_SHA256'),
        'signing_secret' => env('KYC_API_SIGNING_SECRET'),
        'allowed_ips'    => KycApiSettings::parseIpList(env('KYC_API_ALLOWED_IPS')),
    ],

    'max_clock_skew_seconds'      => 300,
    'replay_ttl_seconds'          => 600,
    'idempotency_ttl_hours'       => 24,
    'in_progress_stale_minutes'   => 10,
    'next_number_search_cap'      => 10000,
    // Seconds to wait for another approval of the same NID to finish.
    'nid_lock_seconds'            => 10,
];
