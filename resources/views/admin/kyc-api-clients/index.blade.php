<x-admin-layout>
    <x-slot name="header">KYC API users</x-slot>

    <div class="page-header-row">
        <div>
            <h2 class="page-title">KYC API users</h2>
            <p class="page-subtitle">Servers allowed to call <code>/api/kyc</code>: each logs in with its username and password for a 15-minute token, only from its own IPs. Business rules are in <a href="{{ route('admin.settings.index') }}" class="text-indigo-600 hover:text-indigo-800">System Settings → KYC API</a>.</p>
        </div>
        <div class="page-actions">
            <a href="{{ route('admin.kyc-api-clients.create') }}" class="btn-action-primary-admin">New API user</a>
        </div>
    </div>

    @if ($secrets)
        @include('admin.kyc-api-clients._secrets', ['secrets' => $secrets])
    @endif

    <div class="bg-white rounded-xl border border-gray-200 overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200">
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Name</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Username</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Allowed IPs</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Last used</th>
                    <th class="px-3 py-2 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Accounts created</th>
                    <th class="px-3 py-2 text-center text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($clients as $c)
                    <tr class="{{ $loop->even ? 'bg-gray-50/50' : 'bg-white' }} border-b border-gray-100">
                        <td class="px-3 py-2 font-medium text-gray-900">{{ $c->name }}</td>
                        <td class="px-3 py-2 font-mono text-gray-700">
                            {{ $c->username }}
                            @if (empty($c->getAttributes()['password']))
                                <div class="font-sans text-xs text-amber-700">No password set</div>
                            @endif
                        </td>
                        <td class="px-3 py-2 font-mono text-gray-700">
                            @forelse ($c->allowed_ips as $ip)
                                <div>{{ $ip }}</div>
                            @empty
                                <span class="text-amber-700 font-sans">None — add one before calls can pass</span>
                            @endforelse
                        </td>
                        <td class="px-3 py-2">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full {{ $c->is_active ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                                <span class="text-sm font-medium {{ $c->is_active ? 'text-emerald-700' : 'text-red-700' }}">{{ $c->is_active ? 'Active' : 'Disabled' }}</span>
                            </span>
                        </td>
                        <td class="px-3 py-2 text-gray-600">
                            @if ($c->last_used_at)
                                {{ $c->last_used_at->diffForHumans() }}<div class="text-xs text-gray-500 font-mono">{{ $c->last_used_ip }}</div>
                            @else
                                Never
                            @endif
                        </td>
                        <td class="px-3 py-2 text-right text-gray-700">{{ number_format($c->accounts_count) }}</td>
                        <td class="px-3 py-2">
                            <div class="flex items-center justify-center gap-1 flex-wrap">
                                <a href="{{ route('admin.kyc-api-clients.edit', $c) }}" class="btn-secondary !py-1 !px-2 text-xs">Edit</a>
                                <form method="POST" action="{{ route('admin.kyc-api-clients.toggle', $c) }}"
                                      onsubmit="return confirm(@js(($c->is_active ? 'Disable ' : 'Enable ') . $c->name . '?'))">
                                    @csrf
                                    <button class="btn-secondary !py-1 !px-2 text-xs">{{ $c->is_active ? 'Disable' : 'Enable' }}</button>
                                </form>
                                <form method="POST" action="{{ route('admin.kyc-api-clients.password', $c) }}"
                                      onsubmit="return confirm(@js('Set a new generated password for ' . $c->username . '? The current password and its tokens stop working immediately.'))">
                                    @csrf
                                    <input type="hidden" name="generate_password" value="1">
                                    <button class="btn-secondary !py-1 !px-2 text-xs">New password</button>
                                </form>
                                @if ($c->accounts_count === 0)
                                    <form method="POST" action="{{ route('admin.kyc-api-clients.destroy', $c) }}"
                                          onsubmit="return confirm(@js('Delete ' . $c->name . '?'))">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn-secondary !py-1 !px-2 text-xs text-red-700">Delete</button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-12 text-gray-500">
                            No API users yet. <a href="{{ route('admin.kyc-api-clients.create') }}" class="text-indigo-600 hover:text-indigo-800">Create the first one</a>.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-admin-layout>
