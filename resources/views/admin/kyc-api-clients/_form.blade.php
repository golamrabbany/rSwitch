{{-- Shared fields for create/edit. $client is null on create. --}}
<div class="form-card">
    <div class="form-card-header">
        <h3 class="form-card-title">API user</h3>
        <p class="form-card-subtitle">Who calls the KYC API, and from which servers</p>
    </div>
    <div class="form-card-body space-y-4">
        <div>
            <label for="name" class="form-label">Name</label>
            <input type="text" id="name" name="name" maxlength="100" required class="form-input"
                   value="{{ old('name', $client?->name) }}" placeholder="KYC portal">
            @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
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
