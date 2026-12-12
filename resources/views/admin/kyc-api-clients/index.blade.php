<x-admin-layout>
    <x-slot name="header">KYC API users</x-slot>

    @php
        $hasPassword = fn ($c) => ! empty($c->getAttributes()['password']);
        $reopen = $errors->has('password') ? (int) old('_client') : 0;
    @endphp

    <div x-data="kycApiUsers(@js($reopen))" @keydown.escape.window="closeAll()">

        <div class="page-header-row">
            <div>
                <h2 class="page-title">KYC API users</h2>
                <p class="page-subtitle">Servers that call <code>/api/kyc</code>. Each logs in with its username and password for a 15-minute token, only from its own IPs. API users cannot sign in to rSwitch.</p>
            </div>
            <div class="page-actions flex items-center gap-2">
                <a href="{{ route('admin.kyc-api-clients.docs') }}" target="_blank" rel="noopener" class="btn-secondary inline-flex items-center gap-1.5 whitespace-nowrap">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
                    API documentation
                </a>
                <button type="button" @click="$dispatch('kyc-form', { mode: 'create' })" class="btn-action-primary-admin inline-flex items-center gap-1.5 whitespace-nowrap">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                    New API user
                </button>
            </div>
        </div>

        @if ($secrets)
            @include('admin.kyc-api-clients._secrets', ['secrets' => $secrets])
        @endif

        {{-- Setup checklist: what still stops the API from accepting calls --}}
        @if ($setup['ready'])
            <div class="mb-4 flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
                <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                <span class="font-medium">Live</span> — the KYC API is accepting requests.
                <a href="{{ route('admin.settings.index') }}" class="ml-auto text-emerald-700 underline">Business rules</a>
            </div>
        @else
            @php $doneCount = collect($setup['steps'])->where('done', true)->count(); @endphp
            <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" x-data="{ open: true }">
                <button type="button" class="flex w-full items-center gap-2 text-left text-sm" @click="open = !open">
                    <span class="w-2 h-2 rounded-full bg-amber-500"></span>
                    <span class="font-semibold text-amber-900">Not accepting requests yet</span>
                    <span class="text-amber-800">— {{ $doneCount }} of {{ count($setup['steps']) }} steps done</span>
                    <svg class="ml-auto w-4 h-4 text-amber-700 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
                </button>
                <ol x-show="open" x-collapse class="mt-2 grid gap-1.5 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($setup['steps'] as $i => $step)
                        <li class="flex items-start gap-2 text-sm">
                            @if ($step['done'])
                                <svg class="mt-0.5 w-4 h-4 shrink-0 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                <span class="text-gray-500">{{ $step['label'] }}</span>
                            @else
                                <span class="mt-0.5 flex w-4 h-4 shrink-0 items-center justify-center rounded-full border border-amber-500 text-[10px] font-semibold text-amber-700">{{ $i + 1 }}</span>
                                <span>
                                    <span class="font-medium text-gray-900">{{ $step['label'] }}</span>
                                    <span class="block text-xs text-amber-800">
                                        @if ($step['url'])<a href="{{ $step['url'] }}" class="underline">{{ $step['hint'] }}</a>@else{{ $step['hint'] }}@endif
                                    </span>
                                </span>
                            @endif
                        </li>
                    @endforeach
                </ol>
            </div>
        @endif

        {{-- Summary bar --}}
        <div class="mb-2 flex items-center gap-2 text-sm text-gray-600">
            <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/></svg>
            <span>KYC API Users Total : <b class="text-gray-900">{{ $clients->count() }}</b></span>
            <span class="text-gray-300">·</span>
            <span>Active : <b class="text-gray-900">{{ $clients->where('is_active', true)->count() }}</b></span>
        </div>

        <div class="bg-white rounded-xl border border-gray-200 overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200 bg-gray-50">
                        <th class="px-3 py-2 w-10 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">SL</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">API user</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Allowed IPs</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Last used</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Accounts</th>
                        <th class="px-3 py-2 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($clients as $c)
                        @php
                            $pw = $hasPassword($c);
                            $row = ['id' => $c->id, 'name' => $c->name, 'username' => $c->username, 'active' => $c->is_active,
                                    'hasPassword' => $pw, 'accounts' => $c->accounts_count,
                                    'passwordUrl' => route('admin.kyc-api-clients.password', $c),
                                    'toggleUrl' => route('admin.kyc-api-clients.toggle', $c),
                                    'deleteUrl' => route('admin.kyc-api-clients.destroy', $c)];
                        @endphp
                        <tr class="group {{ $loop->even ? 'bg-gray-50/50' : 'bg-white' }} border-b border-gray-100 hover:bg-indigo-50/50 transition-colors">
                            <td class="px-3 py-2 text-gray-400">{{ $loop->iteration }}</td>
                            <td class="px-3 py-2">
                                <div class="font-medium text-gray-900">{{ $c->name }}</div>
                                <div class="flex items-center gap-2">
                                    <button type="button" class="inline-flex items-center gap-1 font-mono text-xs text-gray-600 hover:text-indigo-700"
                                            title="Copy username" @click="copy(@js($c->username), 'u{{ $c->id }}')">
                                        {{ $c->username }}
                                        <svg x-show="copied !== 'u{{ $c->id }}'" class="w-3.5 h-3.5 opacity-0 group-hover:opacity-100 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
                                        <svg x-show="copied === 'u{{ $c->id }}'" x-cloak class="w-3.5 h-3.5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                    </button>
                                    @unless ($pw)
                                        <button type="button" class="text-xs font-medium text-amber-700 underline" @click="openPassword(@js($row))">Set password</button>
                                    @endunless
                                </div>
                            </td>
                            <td class="px-3 py-2">
                                <div class="flex flex-wrap gap-1">
                                    @forelse ($c->allowed_ips as $ip)
                                        <button type="button" title="Copy IP" @click="copy(@js($ip), 'ip{{ $c->id }}-{{ $loop->index }}')"
                                                class="inline-flex items-center rounded-md bg-gray-100 px-1.5 py-0.5 font-mono text-xs text-gray-700 hover:bg-indigo-100"
                                                :class="copied === 'ip{{ $c->id }}-{{ $loop->index }}' ? 'bg-emerald-100 text-emerald-800' : ''">{{ $ip }}</button>
                                    @empty
                                        <a href="{{ route('admin.kyc-api-clients.edit', $c) }}" @click.prevent="$dispatch('kyc-form', { mode: 'edit', id: {{ $c->id }} })" class="inline-flex items-center gap-1 rounded-md border border-dashed border-amber-500 px-1.5 py-0.5 text-xs font-medium text-amber-700 hover:bg-amber-50">
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 4v16m8-8H4"/></svg>
                                            Add IP
                                        </a>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1.5">
                                    <span class="w-2 h-2 rounded-full {{ ! $c->is_active ? 'bg-red-500' : ($pw && $c->allowed_ips !== [] ? 'bg-emerald-500' : 'bg-amber-500') }}"></span>
                                    <span class="font-medium {{ ! $c->is_active ? 'text-red-700' : ($pw && $c->allowed_ips !== [] ? 'text-emerald-700' : 'text-amber-700') }}">
                                        {{ ! $c->is_active ? 'Disabled' : ($pw && $c->allowed_ips !== [] ? 'Active' : 'Incomplete') }}
                                    </span>
                                </span>
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap text-gray-600">
                                @if ($c->last_used_at)
                                    <span title="{{ $c->last_used_at->format('Y-m-d H:i:s') }}">{{ $c->last_used_at->diffForHumans() }}</span>
                                    <div class="text-xs text-gray-400 font-mono">{{ $c->last_used_ip }}</div>
                                @else
                                    <span class="text-gray-400">Never</span>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums text-gray-700">{{ number_format($c->accounts_count) }}</td>
                            <td class="px-3 py-2">
                                <div class="flex items-center justify-end gap-1.5">
                                    <button type="button" title="Set password" @click="openPassword(@js($row))"
                                            class="p-1.5 rounded-md text-indigo-600 opacity-60 group-hover:opacity-100 hover:bg-indigo-100">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
                                    </button>
                                    <a href="{{ route('admin.kyc-api-clients.edit', $c) }}" @click.prevent="$dispatch('kyc-form', { mode: 'edit', id: {{ $c->id }} })" title="Edit name, username, IPs"
                                       class="p-1.5 rounded-md text-amber-600 opacity-60 group-hover:opacity-100 hover:bg-amber-100">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                                    </a>
                                    <button type="button" title="{{ $c->is_active ? 'Disable' : 'Enable' }}" @click="openConfirm('toggle', @js($row))"
                                            class="p-1.5 rounded-md opacity-60 group-hover:opacity-100 {{ $c->is_active ? 'text-gray-600 hover:bg-gray-200' : 'text-emerald-600 hover:bg-emerald-50' }}">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.636 5.636a9 9 0 1012.728 0M12 3v9"/></svg>
                                    </button>
                                    @if ($c->accounts_count === 0)
                                        <button type="button" title="Delete" @click="openConfirm('delete', @js($row))"
                                                class="p-1.5 rounded-md text-red-600 opacity-60 group-hover:opacity-100 hover:bg-red-100">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        </button>
                                    @else
                                        <span title="Has created accounts: kept for the record. Disable it instead." class="p-1.5 text-gray-300 cursor-not-allowed">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                                        </span>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center py-12 text-gray-500">
                                No API users yet. <button type="button" @click="$dispatch('kyc-form', { mode: 'create' })" class="text-indigo-600 hover:text-indigo-800">Create the first one</button>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.kyc-api-clients._form-modal', ['clients' => $clients, 'form' => $form])

        {{-- Set password dialog --}}
        <div x-show="pw.open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div class="absolute inset-0 bg-gray-900/50" @click="closeAll()" x-show="pw.open" x-transition.opacity></div>
            <form method="POST" :action="pw.client.passwordUrl" x-show="pw.open" x-transition
                  class="relative w-full max-w-md rounded-xl bg-white shadow-xl" @submit="busy = true">
                @csrf
                <input type="hidden" name="_client" :value="pw.client.id">
                <input type="hidden" name="generate_password" :value="pw.mode === 'generate' ? 1 : 0">
                <div class="border-b border-gray-200 px-5 py-4">
                    <h3 class="text-base font-semibold text-gray-900">Set password</h3>
                    <p class="text-sm text-gray-500"><span x-text="pw.client.name"></span> · <span class="font-mono" x-text="pw.client.username"></span></p>
                </div>
                <div class="space-y-3 px-5 py-4">
                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex cursor-pointer items-start gap-2 rounded-lg border p-3 text-sm" :class="pw.mode === 'generate' ? 'border-indigo-500 bg-indigo-50' : 'border-gray-200'">
                            <input type="radio" value="generate" x-model="pw.mode" class="mt-0.5">
                            <span><span class="font-medium text-gray-900">Generate</span><span class="block text-xs text-gray-500">24 random characters</span></span>
                        </label>
                        <label class="flex cursor-pointer items-start gap-2 rounded-lg border p-3 text-sm" :class="pw.mode === 'type' ? 'border-indigo-500 bg-indigo-50' : 'border-gray-200'">
                            <input type="radio" value="type" x-model="pw.mode" class="mt-0.5" @change="$nextTick(() => $refs.pwInput.focus())">
                            <span><span class="font-medium text-gray-900">Type my own</span><span class="block text-xs text-gray-500">At least 12 characters</span></span>
                        </label>
                    </div>
                    <div x-show="pw.mode === 'type'">
                        <div class="relative">
                            <input x-ref="pwInput" :type="pw.show ? 'text' : 'password'" name="password" x-model="pw.value" :disabled="pw.mode !== 'type'"
                                   autocomplete="new-password" class="form-input pr-16 font-mono" placeholder="New password">
                            <button type="button" class="absolute inset-y-0 right-0 px-3 text-xs font-medium text-gray-500 hover:text-gray-800" @click="pw.show = !pw.show" x-text="pw.show ? 'Hide' : 'Show'"></button>
                        </div>
                        <p class="mt-1 text-xs" :class="pw.value.length >= 12 ? 'text-emerald-700' : 'text-gray-500'">
                            <span x-text="pw.value.length"></span> / 12 characters minimum
                        </p>
                    </div>
                    @error('password')
                        <p class="text-sm text-red-600">{{ $message }}</p>
                    @enderror
                    <p x-show="pw.client.hasPassword" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                        The current password and every token issued with it stop working at once. Update <code>BILLING_API_PASSWORD</code> on the KYC server right after.
                    </p>
                    <p class="text-xs text-gray-500">The password is shown once after saving; rSwitch keeps only its hash.</p>
                </div>
                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3 rounded-b-xl">
                    <button type="button" class="btn-secondary" @click="closeAll()">Cancel</button>
                    <button type="submit" class="btn-action-primary-admin disabled:opacity-50" :disabled="busy || (pw.mode === 'type' && pw.value.length < 12)">
                        <span x-text="busy ? 'Saving…' : 'Set password'"></span>
                    </button>
                </div>
            </form>
        </div>

        {{-- Confirm dialog (disable / enable / delete) --}}
        <div x-show="cf.open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
            <div class="absolute inset-0 bg-gray-900/50" @click="closeAll()" x-show="cf.open" x-transition.opacity></div>
            <form method="POST" :action="cf.url" x-show="cf.open" x-transition class="relative w-full max-w-md rounded-xl bg-white shadow-xl" @submit="busy = true">
                @csrf
                <template x-if="cf.kind === 'delete'"><input type="hidden" name="_method" value="DELETE"></template>
                <div class="px-5 py-4">
                    <h3 class="text-base font-semibold text-gray-900" x-text="cf.title"></h3>
                    <p class="mt-1 text-sm text-gray-600" x-text="cf.body"></p>
                </div>
                <div class="flex justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-3 rounded-b-xl">
                    <button type="button" class="btn-secondary" @click="closeAll()">Cancel</button>
                    <button type="submit" :disabled="busy" class="rounded-lg px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                            :class="cf.danger ? 'bg-red-600 hover:bg-red-700' : 'bg-indigo-600 hover:bg-indigo-700'" x-text="busy ? 'Working…' : cf.button"></button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function kycApiUsers(reopenId) {
            const rows = @js($clients->mapWithKeys(fn ($c) => [$c->id => [
                'id' => $c->id, 'name' => $c->name, 'username' => $c->username, 'hasPassword' => $hasPassword($c),
                'passwordUrl' => route('admin.kyc-api-clients.password', $c),
            ]]));
            return {
                busy: false,
                copied: null,
                pw: { open: false, mode: 'generate', value: '', show: false, client: {} },
                cf: { open: false, kind: '', url: '', title: '', body: '', button: '', danger: false },
                init() {
                    if (reopenId && rows[reopenId]) { this.openPassword(rows[reopenId]); this.pw.mode = 'type'; }
                },
                copy(text, key) {
                    navigator.clipboard.writeText(text).then(() => { this.copied = key; setTimeout(() => { if (this.copied === key) this.copied = null; }, 1500); });
                },
                openPassword(c) {
                    this.pw = { open: true, mode: 'generate', value: '', show: false, client: c };
                },
                openConfirm(kind, c) {
                    if (kind === 'delete') {
                        this.cf = { open: true, kind, url: c.deleteUrl, title: `Delete ${c.name}?`, danger: true, button: 'Delete',
                            body: 'It has created no accounts. Its login stops working at once; this cannot be undone.' };
                    } else if (c.active) {
                        this.cf = { open: true, kind, url: c.toggleUrl, title: `Disable ${c.name}?`, danger: true, button: 'Disable',
                            body: 'Its tokens stop at once and its logins are refused until it is enabled again. Other API users keep working.' };
                    } else {
                        this.cf = { open: true, kind, url: c.toggleUrl, title: `Enable ${c.name}?`, danger: false, button: 'Enable',
                            body: 'It can log in again with its current password.' };
                    }
                },
                closeAll() { if (this.busy) return; this.pw.open = false; this.cf.open = false; },
            };
        }
    </script>
</x-admin-layout>
