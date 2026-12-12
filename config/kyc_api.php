<?php

/*
| KYC portal provisioning API (/api/kyc/*). Callers are API users (username + password -> JWT, IP
| whitelist) managed in the admin panel (Admin Management -> KYC API Users). Business rules (reseller, rate group, channels, SIP cap, signup
| balance, codecs) are System Settings, group "kyc_api".
*/
return [
    'idempotency_ttl_hours'       => 24,
    'in_progress_stale_minutes'   => 10,
    'next_number_search_cap'      => 10000,
    // Seconds to wait for another approval of the same NID to finish.
    'nid_lock_seconds'            => 10,
];
