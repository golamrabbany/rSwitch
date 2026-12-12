<?php

namespace App\Services\KycApi;

use App\Models\RateGroup;
use App\Models\SystemSetting;
use App\Models\User;

/**
 * Everything the KYC API needs to know about its own configuration.
 *
 * Secrets + IP allowlist come from config/kyc_api.php (.env); business rules come from
 * System Settings (group "kyc_api") so an admin can change them without a deploy.
 */
class KycApiSettings
{
    /** Parse "1.2.3.4, 5.6.7.8" into a clean list. Used by config/kyc_api.php. */
    public static function parseIpList(?string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $list)), fn ($ip) => $ip !== ''));
    }

    /** All of: secrets, IPs, master switch, an active reseller parent and an existing rate group. */
    public function isReady(): bool
    {
        return $this->tokenSha256() !== null
            && $this->signingSecret() !== null
            && $this->allowedIps() !== []
            && (bool) SystemSetting::get('kyc_api_enabled', false)
            && $this->parent() !== null
            && $this->rateGroupId() !== null;
    }

    public function allowedIps(): array
    {
        return (array) config('kyc_api.allowed_ips', []);
    }

    public function tokenSha256(): ?string
    {
        return config('kyc_api.token_sha256') ?: null;
    }

    public function signingSecret(): ?string
    {
        return config('kyc_api.signing_secret') ?: null;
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
