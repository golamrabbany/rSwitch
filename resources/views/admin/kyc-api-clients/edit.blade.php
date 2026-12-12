<x-admin-layout>
    <x-slot name="header">Edit KYC API user</x-slot>

    <div class="page-header-row">
        <div>
            <h2 class="page-title">Edit {{ $client->name }}</h2>
            <p class="page-subtitle">Enter a new password only to change it; saving one stops the current tokens</p>
        </div>
        <div class="page-actions">
            <a href="{{ route('admin.kyc-api-clients.index') }}" class="btn-action-secondary">Back to API users</a>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.kyc-api-clients.update', $client) }}" class="max-w-2xl space-y-6">
        @csrf
        @method('PUT')
        @include('admin.kyc-api-clients._form', ['client' => $client])
        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('admin.kyc-api-clients.index') }}" class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary">Save</button>
        </div>
    </form>
</x-admin-layout>
