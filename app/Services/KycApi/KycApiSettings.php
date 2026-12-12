<?php

namespace App\Services\KycApi;

use App\Models\KycApiClient;
use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;

/**
 * Everything the KYC API needs to know about its own configuration.
 *
 * Callers (token, secret, IPs) are API users in kyc_api_clients, managed in the admin panel;
 * business rules come from System Settings (group "kyc_api"). Both change without a deploy.
 */
class KycApiSettings
{
    /** Parse "1.2.3.4, 5.6.7.8" into a clean list. Used by config/kyc_api.php (legacy import). */
    public static function parseIpList(?string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $list)), fn ($ip) => $ip !== ''));
    }

    /** All of: master switch, an active reseller parent, an existing rate group and an active API user. */
    public function isReady(): bool
    {
        return (bool) SystemSetting::get('kyc_api_enabled', false)
            && $this->parent() !== null
            && $this->rateGroupId() !== null
            && KycApiClient::where('is_active', true)->exists();
    }

    /** The reseller KYC clients go under, only if it is an active reseller. */
    public function parent(): ?User
    {
        $id = (int) SystemSetting::get('kyc_api_parent_id', 0);

        return $id > 0
            ? User::whereKey($id)->where('role', 'reseller')->where('status', 'active')->first()
            : null;
    }

    public function rateGroupId(): ?int
    {
        $id = (int) SystemSetting::get('kyc_api_rate_group_id', 0);

        return $id > 0 && RateGroup::whereKey($id)->exists() ? $id : null;
    }

    public function channelsPerSip(): int
    {
        return max(1, (int) SystemSetting::get('kyc_api_channels_per_sip', 2));
    }

    public function maxSipPerCustomer(): int
    {
        return max(1, (int) SystemSetting::get('kyc_api_max_sip_per_customer', 5));
    }

    /** bcmath string, 4 decimals. */
    public function signupBalance(): string
    {
        $raw = (string) SystemSetting::get('kyc_api_signup_balance', '0');

        return bcadd(is_numeric($raw) && $raw >= 0 ? $raw : '0', '0', 4);
    }

    public function codecs(): string
    {
        return (string) SystemSetting::get('kyc_api_codecs', 'ulaw,alaw,g729') ?: 'ulaw,alaw,g729';
    }
}
