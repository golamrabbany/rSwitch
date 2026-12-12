<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class SystemSetting extends Model
{
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['key', 'value', 'type', 'group', 'sort_order', 'label', 'description'];

    /**
     * Get a setting value with optional default.
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        $setting = Cache::remember("setting:{$key}", 300, function () use ($key) {
            return static::find($key);
        });

        if (!$setting || $setting->value === null) {
            return $default;
        }

        return match ($setting->type) {
            'integer' => (int) $setting->value,
            'float'   => (float) $setting->value,
            'boolean' => filter_var($setting->value, FILTER_VALIDATE_BOOLEAN),
            'json'    => json_decode($setting->value, true),
            default   => $setting->value,
        };
    }

    /**
     * Resolved multi-domain hostnames (DB-backed with config() fallback).
     * Empty/blank values are normalized to null so callers can rely on
     * `?? config(...)` chains.
     */
    public static function domains(): array
    {
        $resolve = fn (string $key) => static::get($key, config("app.{$key}")) ?: null;

        return [
            'admin' => $resolve('admin_domain'),
            'reseller' => $resolve('reseller_domain'),
            'client' => $resolve('client_domain'),
        ];
    }

    /**
     * Set a setting value.
     */
    public static function set(string $key, mixed $value): void
    {
        $setting = static::find($key);

        if ($setting) {
            $storeValue = is_array($value) ? json_encode($value) : (string) $value;
            $setting->update(['value' => $storeValue]);
        } else {
            static::create([
                'key'   => $key,
                'value' => is_array($value) ? json_encode($value) : (string) $value,
                'type'  => is_array($value) ? 'json' : (is_bool($value) ? 'boolean' : 'string'),
            ]);
        }

        Cache::forget("setting:{$key}");
    }

    /**
     * Get all settings grouped.
     */
    public static function allGrouped(): array
    {
        return static::orderBy('group')->orderBy('key')
            ->get()
            ->groupBy('group')
            ->toArray();
    }

    /**
     * Seed default settings.
     */
    public static function seedDefaults(): void
    {
        $defaults = [
            ['key' => 'company_name', 'value' => 'rSwitch', 'type' => 'string', 'group' => 'general', 'sort_order' => 1, 'label' => 'Company Name', 'description' => 'Company name shown in invoices and emails.'],
            ['key' => 'company_address', 'value' => '', 'type' => 'string', 'group' => 'general', 'sort_order' => 2, 'label' => 'Company Address', 'description' => 'Full company address for invoices.'],
            ['key' => 'company_email', 'value' => '', 'type' => 'string', 'group' => 'general', 'sort_order' => 3, 'label' => 'Support Email', 'description' => 'Email displayed in notifications.'],
            ['key' => 'default_currency', 'value' => 'USD', 'type' => 'string', 'group' => 'general', 'sort_order' => 4, 'label' => 'Default Currency', 'description' => 'Currency code for new users.'],
            ['key' => 'timezone', 'value' => 'Asia/Dhaka', 'type' => 'string', 'group' => 'general', 'sort_order' => 5, 'label' => 'Timezone', 'description' => 'Application timezone — all dates/times (CDRs, reports, dashboards) are displayed in this zone. Default Asia/Dhaka (GMT+6).'],

            ['key' => 'default_billing_type', 'value' => 'prepaid', 'type' => 'string', 'group' => 'billing', 'sort_order' => 1, 'label' => 'Default Billing Type', 'description' => 'Default billing type for new users (prepaid or postpaid).'],
            ['key' => 'default_credit_limit', 'value' => '0', 'type' => 'float', 'group' => 'billing', 'sort_order' => 2, 'label' => 'Default Credit Limit', 'description' => 'Default credit limit for postpaid users.'],
            ['key' => 'low_balance_threshold', 'value' => '5.00', 'type' => 'float', 'group' => 'billing', 'sort_order' => 3, 'label' => 'Low Balance Threshold', 'description' => 'Send low-balance alerts when balance drops below this.'],
            ['key' => 'invoice_prefix', 'value' => 'INV', 'type' => 'string', 'group' => 'billing', 'sort_order' => 4, 'label' => 'Invoice Number Prefix', 'description' => 'Prefix for auto-generated invoice numbers.'],
            ['key' => 'invoice_due_days', 'value' => '30', 'type' => 'integer', 'group' => 'billing', 'sort_order' => 5, 'label' => 'Invoice Due Days', 'description' => 'Days until invoice is due after issuance.'],

            ['key' => 'default_max_channels', 'value' => '10', 'type' => 'integer', 'group' => 'sip', 'sort_order' => 1, 'label' => 'Default Max Channels', 'description' => 'Default max concurrent calls per SIP account.'],
            ['key' => 'sip_password_length', 'value' => '20', 'type' => 'integer', 'group' => 'sip', 'sort_order' => 2, 'label' => 'Auto Password Length', 'description' => 'Length of auto-generated SIP passwords.'],
            ['key' => 'default_codec_allow', 'value' => 'ulaw,alaw,g729,opus', 'type' => 'string', 'group' => 'sip', 'sort_order' => 3, 'label' => 'Default Codecs', 'description' => 'Default allowed codecs for new SIP accounts.'],
            ['key' => 'sip_pin_prefix', 'value' => '', 'type' => 'string', 'group' => 'sip', 'sort_order' => 4, 'label' => 'SIP PIN Prefix', 'description' => 'Required prefix for SIP account usernames (e.g. 100, 200). Leave empty for no prefix.'],
            ['key' => 'sip_pin_min_length', 'value' => '4', 'type' => 'integer', 'group' => 'sip', 'sort_order' => 5, 'label' => 'SIP PIN Min Length', 'description' => 'Minimum digits after prefix. E.g. prefix "100" + min 4 = total 7 digits (1000001).'],
            ['key' => 'sip_pin_max_length', 'value' => '10', 'type' => 'integer', 'group' => 'sip', 'sort_order' => 6, 'label' => 'SIP PIN Max Length', 'description' => 'Maximum digits after prefix. E.g. prefix "100" + max 10 = total 13 digits.'],

            // Payment Gateways
            ['key' => 'sslcommerz_enabled', 'value' => '0', 'type' => 'boolean', 'group' => 'payment_gateways', 'sort_order' => 10, 'label' => 'Enable SSLCommerz', 'description' => 'Allow SSLCommerz payments (Bangladesh).'],
            ['key' => 'sslcommerz_sandbox', 'value' => '1', 'type' => 'boolean', 'group' => 'payment_gateways', 'sort_order' => 11, 'label' => 'SSLCommerz Sandbox Mode', 'description' => 'Use sandbox environment for testing.'],
            ['key' => 'sslcommerz_store_id', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 12, 'label' => 'SSLCommerz Store ID', 'description' => 'Your SSLCommerz Store ID.'],
            ['key' => 'sslcommerz_store_password', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 13, 'label' => 'SSLCommerz Store Password', 'description' => 'Your SSLCommerz Store Password (secret).'],
            ['key' => 'bkash_enabled', 'value' => '0', 'type' => 'boolean', 'group' => 'payment_gateways', 'sort_order' => 20, 'label' => 'Enable bKash', 'description' => 'Allow bKash payments (Bangladesh mobile banking).'],
            ['key' => 'bkash_sandbox', 'value' => '1', 'type' => 'boolean', 'group' => 'payment_gateways', 'sort_order' => 21, 'label' => 'bKash Sandbox Mode', 'description' => 'Use sandbox environment for testing.'],
            ['key' => 'bkash_app_key', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 22, 'label' => 'bKash App Key', 'description' => 'bKash Tokenized Checkout App Key.'],
            ['key' => 'bkash_app_secret', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 23, 'label' => 'bKash App Secret', 'description' => 'bKash Tokenized Checkout App Secret.'],
            ['key' => 'bkash_username', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 24, 'label' => 'bKash Username', 'description' => 'bKash merchant username.'],
            ['key' => 'bkash_password', 'value' => '', 'type' => 'string', 'group' => 'payment_gateways', 'sort_order' => 25, 'label' => 'bKash Password', 'description' => 'bKash merchant password.'],

            // Multi-domain — strict role-vs-host enforcement. Editing here only
            // changes Laravel'\''s routing; nginx server_name and DNS must be
            // updated separately (manual SSH on the server).
            ['key' => 'admin_domain',    'value' => env('ADMIN_DOMAIN', ''),    'type' => 'string', 'group' => 'multi_domain', 'sort_order' => 1, 'label' => 'Admin Domain',    'description' => 'Subdomain that serves the admin / super_admin / recharge_admin portal (e.g. admin.example.com). Hostname only — no protocol, no path.'],
            ['key' => 'reseller_domain', 'value' => env('RESELLER_DOMAIN', ''), 'type' => 'string', 'group' => 'multi_domain', 'sort_order' => 2, 'label' => 'Reseller Domain', 'description' => 'Subdomain that serves the reseller portal.'],
            ['key' => 'client_domain',   'value' => env('CLIENT_DOMAIN', ''),   'type' => 'string', 'group' => 'multi_domain', 'sort_order' => 3, 'label' => 'Client Domain',   'description' => 'Subdomain that serves the client portal.'],

            ['key' => 'webrtc_listen_enabled', 'value' => '0', 'type' => 'boolean', 'group' => 'listen', 'sort_order' => 1, 'label' => 'WebRTC live listening', 'description' => 'Allow the super admin to listen to live calls from the browser over WebRTC.'],

            // KYC portal provisioning API (/api/kyc/*). Secrets + allowed IPs are .env only.
            ['key' => 'kyc_api_enabled', 'value' => '0', 'type' => 'boolean', 'group' => 'kyc_api', 'sort_order' => 1, 'label' => 'Enable KYC API', 'description' => 'Master switch. Off = every KYC API request is refused (503).'],
            ['key' => 'kyc_api_parent_id', 'value' => '', 'type' => 'integer', 'group' => 'kyc_api', 'sort_order' => 2, 'label' => 'Reseller for KYC clients', 'description' => 'Clients created by the KYC portal go under this reseller. Empty: direct clients (no reseller).'],
            ['key' => 'kyc_api_rate_group_id', 'value' => '', 'type' => 'integer', 'group' => 'kyc_api', 'sort_order' => 3, 'label' => 'Rate group', 'description' => 'Rate group of new KYC clients.'],
            ['key' => 'kyc_api_channels_per_sip', 'value' => '2', 'type' => 'integer', 'group' => 'kyc_api', 'sort_order' => 4, 'label' => 'Channels per SIP account', 'description' => 'Max concurrent calls of each KYC SIP account (1-30).'],
            ['key' => 'kyc_api_max_sip_per_customer', 'value' => '5', 'type' => 'integer', 'group' => 'kyc_api', 'sort_order' => 5, 'label' => 'Max SIP accounts per customer', 'description' => 'Most SIP accounts one KYC customer (NID) may hold in total (1-50).'],
            ['key' => 'kyc_api_signup_balance', 'value' => '0', 'type' => 'float', 'group' => 'kyc_api', 'sort_order' => 6, 'label' => 'Signup balance', 'description' => 'Credited once when a new KYC client is created. 0 = none.'],
            ['key' => 'kyc_api_codecs', 'value' => 'ulaw,alaw,g729', 'type' => 'string', 'group' => 'kyc_api', 'sort_order' => 7, 'label' => 'Codecs', 'description' => 'codec_allow of KYC SIP accounts, comma-separated.'],

            ['key' => 'cdr_retention_days', 'value' => '365', 'type' => 'integer', 'group' => 'system', 'sort_order' => 1, 'label' => 'CDR Retention (Days)', 'description' => 'Auto-purge call records older than this.'],
            ['key' => 'audit_retention_days', 'value' => '180', 'type' => 'integer', 'group' => 'system', 'sort_order' => 2, 'label' => 'Audit Log Retention (Days)', 'description' => 'Auto-purge audit logs older than this.'],
            ['key' => 'api_rate_limit', 'value' => '60', 'type' => 'integer', 'group' => 'system', 'sort_order' => 3, 'label' => 'API Rate Limit', 'description' => 'Max API requests per minute per user.'],
            ['key' => 'session_timeout', 'value' => '120', 'type' => 'integer', 'group' => 'system', 'sort_order' => 4, 'label' => 'Session Timeout (Minutes)', 'description' => 'Inactive session auto-logout time.'],
            ['key' => 'maintenance_mode', 'value' => '0', 'type' => 'boolean', 'group' => 'system', 'sort_order' => 5, 'label' => 'Maintenance Mode', 'description' => 'Block non-admin users during maintenance.'],
            ['key' => 'enable_api_access', 'value' => '1', 'type' => 'boolean', 'group' => 'system', 'sort_order' => 6, 'label' => 'Enable API Access', 'description' => 'Allow REST API access for external integrations.'],
        ];

        foreach ($defaults as $setting) {
            $existing = static::find($setting['key']);
            if ($existing) {
                // Update metadata without overwriting user-set value
                $existing->update(collect($setting)->except('value')->toArray());
            } else {
                static::create($setting);
            }
        }
    }
}
