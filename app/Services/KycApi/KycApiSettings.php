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
    /** All of: master switch, a parent (active reseller, or a super admin for direct clients), an existing rate group and an active API user. */
    public function isReady(): bool
    {
        return (bool) SystemSetting::get('kyc_api_enabled', false)
            && $this->parent() !== null
            && $this->rateGroupId() !== null
            && KycApiClient::where('is_active', true)->exists();
    }

    /** No reseller chosen: KYC clients are direct clients (parent = super admin), like any client without a reseller. */
    public function isDirect(): bool
    {
        return (int) SystemSetting::get('kyc_api_parent_id', 0) <= 0;
    }

    /**
     * The user KYC clients go under: the chosen reseller if it is an active reseller, or with no
     * reseller chosen the oldest active super admin. A reseller that is set but no longer valid gives
     * null (API not ready) rather than silently creating direct clients.
     */
    public function parent(): ?User
    {
        if ($this->isDirect()) {
            return User::where('role', 'super_admin')->where('status', 'active')->orderBy('id')->first();
        }

        return User::whereKey((int) SystemSetting::get('kyc_api_parent_id', 0))
            ->where('role', 'reseller')->where('status', 'active')->first();
    }

    /** The reseller's SIP number ranges; direct clients have no range limit. */
    public function sipRanges(): ?array
    {
        return $this->isDirect() ? null : $this->parent()?->sip_ranges;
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
