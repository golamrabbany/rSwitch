{{-- KYC API — business rules for accounts the KYC portal creates. Callers are managed on the API users page. --}}
@php
    $byKey = collect($items)->keyBy('key');
    $val = fn (string $k) => old("settings.{$k}", $byKey[$k]->value ?? '');
    $resellers = \App\Models\User::where('role', 'reseller')->where('status', 'active')->orderBy('name')->get(['id', 'name']);
    $rateGroups = \App\Models\RateGroup::orderBy('name')->get(['id', 'name']);
    $activeClients = \App\Models\KycApiClient::where('is_active', true)->count();
    $ready = app(\App\Services\KycApi\KycApiSettings::class)->isReady();
@endphp
<div class="form-card-body space-y-4">
    <div class="text-sm {{ $ready ? 'text-emerald-700' : 'text-gray-600' }}">
        @if ($ready)
            The KYC API is accepting requests.
        @elseif ($activeClients === 0)
            Not available: there is no active API user yet.
        @else
            Not available: switch it on and choose a rate group (and, if used, an active reseller).
        @endif
        <a href="{{ route('admin.kyc-api-clients.index') }}" class="ml-1 font-medium text-indigo-600 hover:text-indigo-800">Manage API users ({{ $activeClients }} active)</a>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <div class="form-group md:col-span-2">
            <label class="form-label" for="setting_kyc_api_enabled">Enable KYC API</label>
            <div class="flex items-center gap-3 mt-2">
                <label class="relative inline-flex items-center cursor-pointer">
                    <input type="hidden" name="settings[kyc_api_enabled]" value="0">
                    <input type="checkbox" id="setting_kyc_api_enabled" name="settings[kyc_api_enabled]" value="1"
                           {{ $val('kyc_api_enabled') ? 'checked' : '' }} class="sr-only peer">
                    <div class="w-11 h-6 bg-gray-200 rounded-full peer peer-checked:after:translate-x-full after:content-[''] after:absolute after:top-[2px] after:start-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-indigo-600"></div>
                </label>
                <span class="text-sm text-gray-600">{{ $val('kyc_api_enabled') ? 'Enabled' : 'Disabled' }}</span>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label" for="setting_kyc_api_parent_id">Reseller for KYC clients</label>
            <select id="setting_kyc_api_parent_id" name="settings[kyc_api_parent_id]" class="form-input">
                <option value="">No reseller — direct clients</option>
                @foreach ($resellers as $r)
                    <option value="{{ $r->id }}" @selected((string) $val('kyc_api_parent_id') === (string) $r->id)>{{ $r->name }}</option>
                @endforeach
            </select>
            <p class="form-hint">With no reseller, KYC clients are direct clients under the super admin, like any client without a reseller.</p>
            @error('settings.kyc_api_parent_id')<p class="form-error">{{ $message }}</p>@enderror
        </div>

        <div class="form-group">
            <label class="form-label" for="setting_kyc_api_rate_group_id">Rate group</label>
            <select id="setting_kyc_api_rate_group_id" name="settings[kyc_api_rate_group_id]" class="form-input">
                <option value="">Choose a rate group</option>
                @foreach ($rateGroups as $g)
                    <option value="{{ $g->id }}" @selected((string) $val('kyc_api_rate_group_id') === (string) $g->id)>{{ $g->name }}</option>
                @endforeach
            </select>
            @error('settings.kyc_api_rate_group_id')<p class="form-error">{{ $message }}</p>@enderror
        </div>

        @foreach ([
            'kyc_api_channels_per_sip' => ['Channels per SIP account', 1, 30, 1],
            'kyc_api_max_sip_per_customer' => ['Max SIP accounts per customer', 1, 50, 1],
            'kyc_api_signup_balance' => ['Signup balance', 0, 100000, '0.01'],
        ] as $key => [$label, $min, $max, $step])
            <div class="form-group">
                <label class="form-label" for="setting_{{ $key }}">{{ $label }}</label>
                <input type="number" id="setting_{{ $key }}" name="settings[{{ $key }}]" value="{{ $val($key) }}"
                       min="{{ $min }}" max="{{ $max }}" step="{{ $step }}" class="form-input">
                @if ($byKey[$key]->description ?? null)<p class="form-hint">{{ $byKey[$key]->description }}</p>@endif
                @error("settings.{$key}")<p class="form-error">{{ $message }}</p>@enderror
            </div>
        @endforeach

        <div class="form-group">
            <label class="form-label" for="setting_kyc_api_codecs">Codecs</label>
            <input type="text" id="setting_kyc_api_codecs" name="settings[kyc_api_codecs]" value="{{ $val('kyc_api_codecs') }}" class="form-input">
            @error('settings.kyc_api_codecs')<p class="form-error">{{ $message }}</p>@enderror
        </div>
    </div>
</div>
