{{-- Shared fields for create/edit. $client is null on create. --}}
<div class="form-card">
    <div class="form-card-header">
        <h3 class="form-card-title">API user</h3>
        <p class="form-card-subtitle">A server that calls the KYC API: its login and the IPs it calls from</p>
    </div>
    <div class="form-card-body space-y-4">
        <div>
            <label for="name" class="form-label">Name</label>
            <input type="text" id="name" name="name" maxlength="100" required class="form-input"
                   value="{{ old('name', $client?->name) }}" placeholder="KYC portal">
            @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="username" class="form-label">Username</label>
            <input type="text" id="username" name="username" maxlength="50" required class="form-input font-mono"
                   value="{{ old('username', $client?->username) }}" placeholder="kyc_portal" autocomplete="off" pattern="[a-z0-9._-]{3,50}">
            <p class="mt-1 text-xs text-gray-500">Used only to call the API; it cannot log in to rSwitch. 3-50 lower-case letters, digits, dots, dashes or underscores.</p>
            @error('username') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div x-data="{ gen: {{ old('generate_password') ? 'true' : 'false' }} }">
            <label for="password" class="form-label">Password @if ($client)<span class="text-gray-400">(leave empty to keep the current one)</span>@endif</label>
            <input type="password" id="password" name="password" minlength="12" class="form-input" autocomplete="new-password"
                   :disabled="gen" :required="{{ $client ? 'false' : 'true' }} && !gen">
            <label class="mt-2 inline-flex items-center gap-2 text-sm text-gray-700">
                <input type="checkbox" name="generate_password" value="1" x-model="gen"> Generate a password (24 characters)
            </label>
            <p class="mt-1 text-xs text-gray-500">At least 12 characters. Shown once after saving; rSwitch stores it hashed. Setting a new password stops all current tokens.</p>
            @error('password') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="allowed_ips" class="form-label">Allowed IPs</label>
            <textarea id="allowed_ips" name="allowed_ips" rows="3" required class="form-input font-mono"
                      placeholder="203.0.113.10">{{ old('allowed_ips', $client ? implode("\n", $client->allowed_ips) : '') }}</textarea>
            <p class="mt-1 text-xs text-gray-500">Public IP of the server that calls rSwitch, one per line. Exact addresses only, no ranges. Calls from any other IP are refused.</p>
            @error('allowed_ips') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
    </div>
</div>
