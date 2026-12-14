<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemSetting;
use App\Support\SwitchCodecs;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SystemSettingController extends Controller
{
    public function index()
    {
        // Ensure defaults exist
        SystemSetting::seedDefaults();

        $groupOrder = ['general', 'system', 'sip', 'billing', 'payment_gateways', 'multi_domain', 'listen', 'kyc_api'];
        $settings = SystemSetting::orderBy('sort_order')->get()
            ->groupBy('group')
            ->sortBy(fn($items, $group) => array_search($group, $groupOrder));

        return view('admin.settings.index', compact('settings'));
    }

    /** Every codec in the comma list is one FreeSWITCH negotiates (App\Support\SwitchCodecs). */
    private function switchCodecsRule(): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) {
            $given = array_filter(array_map(fn ($c) => strtolower(trim($c)), explode(',', (string) $value)));
            $bad = array_diff($given, SwitchCodecs::keys());
            if (!$given || $bad) {
                $fail('Codecs must be from ' . implode(', ', SwitchCodecs::keys()) . ' (what the switch supports)'
                    . ($bad ? '; not supported: ' . implode(', ', $bad) : '') . '.');
            }
        };
    }

    public function update(Request $request)
    {
        $request->validate([
            'settings'   => ['required', 'array'],
            'settings.*' => ['nullable', 'string', 'max:2000'],
            // KYC API business rules
            'settings.kyc_api_parent_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('role', 'reseller')],
            'settings.kyc_api_rate_group_id' => ['nullable', 'integer', 'exists:rate_groups,id'],
            'settings.kyc_api_channels_per_sip' => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'settings.kyc_api_max_sip_per_customer' => ['sometimes', 'required', 'integer', 'min:1', 'max:50'],
            'settings.kyc_api_signup_balance' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100000'],
            'settings.sip_channel_limit_mode' => ['sometimes', 'required', Rule::in(['off', 'log', 'enforce'])],
            'settings.account_channel_limit_mode' => ['sometimes', 'required', Rule::in(['off', 'log', 'enforce'])],
            'settings.trunk_channel_limit_mode' => ['sometimes', 'required', Rule::in(['off', 'log', 'enforce'])],
            'settings.kyc_api_codecs' => ['sometimes', 'required', 'regex:/^[a-z0-9]+(,[a-z0-9]+)*$/', $this->switchCodecsRule()],
            'settings.default_codec_allow' => ['sometimes', 'required', $this->switchCodecsRule()],
        ], [], [
            'settings.kyc_api_parent_id' => 'reseller',
            'settings.kyc_api_rate_group_id' => 'rate group',
        ]);

        $changes = [];

        foreach ($request->settings as $key => $value) {
            $setting = SystemSetting::find($key);
            if (!$setting) continue;

            // Skip empty password/secret fields (keep existing value)
            $isSecret = \Str::contains($key, ['password', 'secret']);
            if ($isSecret && ($value === null || $value === '')) continue;

            if ($setting->value !== $value) {
                $changes[$key] = ['old' => $isSecret ? '***' : $setting->value, 'new' => $isSecret ? '***' : $value];
                $setting->update(['value' => $value]);
                \Illuminate\Support\Facades\Cache::forget("setting:{$key}");
            }
        }

        if (!empty($changes)) {
            AuditService::logAction('system_settings.updated', null, $changes);
        }

        return redirect()->route('admin.settings.index')
            ->with('success', 'System settings updated.');
    }
}
