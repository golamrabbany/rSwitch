<x-admin-layout>
    <x-slot name="header">New KYC API user</x-slot>

    <div class="page-header-row">
        <div>
            <h2 class="page-title">New KYC API user</h2>
            <p class="page-subtitle">A username and password for one calling server; the password is shown once after you save</p>
        </div>
        <div class="page-actions">
            <a href="{{ route('admin.kyc-api-clients.index') }}" class="btn-action-secondary">Back to API users</a>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.kyc-api-clients.store') }}" class="max-w-2xl space-y-6">
        @csrf
        @include('admin.kyc-api-clients._form', ['client' => null])
        <div class="flex items-center justify-end gap-3">
            <a href="{{ route('admin.kyc-api-clients.index') }}" class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary">Create API user</button>
        </div>
    </form>
</x-admin-layout>
