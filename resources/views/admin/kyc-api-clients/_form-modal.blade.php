{{--
    Add / edit an API user, in a modal on the list page. Opened with
    $dispatch('kyc-form', { mode: 'create' }) or $dispatch('kyc-form', { mode: 'edit', id: 12 }).
    $form = ['open' => 'create'|'edit:ID'|null, 'old' => [...]|null, 'errors' => [field => message]]
--}}
@php
    $formClients = $clients->mapWithKeys(fn ($c) => [$c->id => [
        'id' => $c->id, 'name' => $c->name, 'username' => $c->username, 'ips' => array_values($c->allowed_ips),
        'hasPassword' => ! empty($c->getAttributes()['password']), 'url' => route('admin.kyc-api-clients.update', $c),
    ]]);
@endphp
<div x-data="kycApiForm(@js(['clients' => $formClients, 'storeUrl' => route('admin.kyc-api-clients.store')] + $form))"
     @kyc-form.window="openFor($event.detail)" @keydown.escape.window="close()">
    <div x-show="show" x-cloak class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" aria-labelledby="kyc-form-title">
        <div class="fixed inset-0 bg-gray-900/50" x-show="show" x-transition.opacity @click="close()"></div>

        <div class="relative flex min-h-full items-start justify-center p-4 sm:items-center">
            <form method="POST" :action="mode === 'edit' ? client.url : storeUrl" novalidate
                  x-show="show" x-transition @submit="submit($event)"
                  class="relative w-full max-w-2xl overflow-hidden rounded-xl bg-white shadow-xl">
                @csrf
                <input type="hidden" name="_method" value="PUT" :disabled="mode !== 'edit'">
                <input type="hidden" name="_form" :value="mode === 'edit' ? 'edit:' + client.id : 'create'">
                <input type="hidden" name="allowed_ips" :value="ips.join('\n')">
                <input type="hidden" name="generate_password" value="1" :disabled="pwMode !== 'generate'">

                {{-- Header --}}
                <div class="flex items-start gap-3 border-b border-gray-200 px-6 py-4">
                    <div class="flex w-10 h-10 shrink-0 items-center justify-center rounded-lg bg-indigo-50 text-indigo-600">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14M5 12a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2M5 12a2 2 0 00-2 2v4a2 2 0 002 2h14a2 2 0 002-2v-4a2 2 0 00-2-2m-2-4h.01M17 16h.01"/></svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 id="kyc-form-title" class="text-base font-semibold text-gray-900" x-text="mode === 'edit' ? 'Edit ' + client.name : 'New API user'"></h3>
                        <p class="text-sm text-gray-500" x-text="mode === 'edit' ? 'Changes take effect on the next call.' : 'A login for one server that calls /api/kyc. It cannot sign in to rSwitch.'"></p>
                    </div>
                    <button type="button" class="rounded-md p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600" @click="close()" aria-label="Close">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <div class="space-y-6 px-6 py-5">
                    {{-- Identity --}}
                    <section>
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Identity</p>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label for="kf-name" class="form-label">Name</label>
                                <input id="kf-name" x-ref="name" type="text" name="name" maxlength="100" x-model="name" @input="suggestUsername()"
                                       class="form-input" placeholder="KYC portal" autocomplete="off">
                                <p x-show="err('name')" x-text="err('name')" class="mt-1 text-xs text-red-600"></p>
                            </div>
                            <div>
                                <label for="kf-username" class="form-label">Username</label>
                                <div class="relative">
                                    <input id="kf-username" type="text" name="username" maxlength="50" x-model="username"
                                           @input="usernameTouched = true; username = username.toLowerCase()"
                                           class="form-input pr-8 font-mono" placeholder="kyc_portal" autocomplete="off" spellcheck="false">
                                    <span class="absolute inset-y-0 right-0 flex items-center pr-3" x-show="username.length">
                                        <svg x-show="usernameOk()" class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                        <svg x-show="!usernameOk()" class="w-4 h-4 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </span>
                                </div>
                                <p x-show="err('username')" x-text="err('username')" class="mt-1 text-xs text-red-600"></p>
                                <p x-show="!err('username')" class="mt-1 text-xs" :class="username && !usernameOk() ? 'text-red-600' : 'text-gray-500'">3–50 lower-case letters, digits, <code>.</code> <code>-</code> <code>_</code></p>
                            </div>
                        </div>
                    </section>

                    {{-- Password --}}
                    <section>
                        <p class="mb-2 text-xs font-semibold uppercase tracking-wider text-gray-500">Password</p>
                        <div class="inline-flex rounded-lg bg-gray-100 p-1 text-sm">
                            <template x-for="opt in pwOptions()" :key="opt.value">
                                <button type="button" class="rounded-md px-3 py-1.5 font-medium transition-colors"
                                        :class="pwMode === opt.value ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'"
                                        @click="pwMode = opt.value; if (opt.value === 'type') $nextTick(() => $refs.pw.focus())" x-text="opt.label"></button>
                            </template>
                        </div>

                        <div x-show="pwMode === 'type'" class="mt-3">
                            <div class="relative">
                                <input x-ref="pw" :type="pwShow ? 'text' : 'password'" name="password" x-model="password" :disabled="pwMode !== 'type'"
                                       autocomplete="new-password" class="form-input pr-16 font-mono" placeholder="At least 12 characters">
                                <button type="button" class="absolute inset-y-0 right-0 px-3 text-xs font-medium text-gray-500 hover:text-gray-800"
                                        @click="pwShow = !pwShow" x-text="pwShow ? 'Hide' : 'Show'"></button>
                            </div>
                            <div class="mt-2 flex items-center gap-2">
                                <div class="h-1.5 flex-1 overflow-hidden rounded-full bg-gray-100">
                                    <div class="h-full rounded-full transition-all" :style="`width:${Math.min(100, password.length / 24 * 100)}%`"
                                         :class="password.length >= 20 ? 'bg-emerald-500' : (password.length >= 12 ? 'bg-amber-500' : 'bg-red-500')"></div>
                                </div>
                                <span class="w-28 text-right text-xs tabular-nums" :class="password.length >= 12 ? 'text-gray-600' : 'text-red-600'"
                                      x-text="password.length + (password.length >= 12 ? ' characters' : ' / 12 minimum')"></span>
                            </div>
                        </div>
                        <p x-show="pwMode === 'generate'" class="mt-2 text-xs text-gray-500">rSwitch makes a 24-character password and shows it once after you save.</p>
                        <p x-show="pwMode === 'keep'" class="mt-2 text-xs text-gray-500">The current password and its tokens keep working.</p>
                        <p x-show="mode === 'edit' && pwMode !== 'keep' && client.hasPassword" class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            Saving stops the current password and every token issued with it. Update <code>BILLING_API_PASSWORD</code> on the KYC server right after.
                        </p>
                        <p x-show="err('password')" x-text="err('password')" class="mt-1 text-xs text-red-600"></p>
                    </section>

                    {{-- Allowed IPs --}}
                    <section>
                        <div class="mb-2 flex items-baseline justify-between">
                            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Allowed IPs</p>
                            <span class="text-xs text-gray-400" x-text="ips.length + (ips.length === 1 ? ' address' : ' addresses')"></span>
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5 rounded-lg border px-2 py-1.5 transition-shadow" style="min-height:2.75rem"
                             :class="ipError || err('allowed_ips') ? 'border-red-500' : (ipFocus ? 'border-indigo-500' : 'border-gray-300')"
                             :style="ipFocus ? 'box-shadow:0 0 0 3px rgba(99,102,241,.2)' : ''" @click="$refs.ip.focus()">
                            <template x-for="(ip, i) in ips" :key="ip">
                                <span class="inline-flex items-center gap-1 rounded-md bg-indigo-50 py-0.5 px-1.5 font-mono text-xs text-indigo-800">
                                    <span x-text="ip"></span>
                                    <button type="button" class="rounded p-0.5 text-indigo-400 hover:bg-indigo-100 hover:text-indigo-700" @click.stop="ips.splice(i, 1)" :aria-label="'Remove ' + ip">
                                        <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                                    </button>
                                </span>
                            </template>
                            <input x-ref="ip" type="text" x-model="ipDraft" spellcheck="false" autocomplete="off"
                                   class="flex-1 p-1 font-mono text-sm" style="min-width:10rem;border:0;outline:none;box-shadow:none"
                                   @focus="ipFocus = true"
                                   :placeholder="ips.length ? 'Add another' : 'e.g. 203.0.113.10 — press Enter'"
                                   @keydown.enter.prevent="addIps(ipDraft)" @keydown.comma.prevent="addIps(ipDraft)" @keydown.space.prevent="addIps(ipDraft)"
                                   @keydown.backspace="if (ipDraft === '' && ips.length) ips.pop()"
                                   @paste.prevent="addIps($event.clipboardData.getData('text'))" @blur="ipFocus = false; if (ipDraft.trim()) addIps(ipDraft)">
                        </div>
                        <p x-show="ipError" x-text="ipError" class="mt-1 text-xs text-red-600"></p>
                        <p x-show="!ipError && err('allowed_ips')" x-text="err('allowed_ips')" class="mt-1 text-xs text-red-600"></p>
                        <p x-show="!ipError && !err('allowed_ips')" class="mt-1 text-xs text-gray-500">The KYC server's <b>public</b> IP. Exact addresses (IPv4 or IPv6), no ranges. Calls from anywhere else get 403.</p>
                    </section>
                </div>

                {{-- Footer --}}
                <div class="flex items-center justify-between gap-3 border-t border-gray-200 bg-gray-50 px-6 py-3">
                    <p class="text-xs text-gray-500">Every change is recorded in the audit log, without the password.</p>
                    <div class="ml-auto flex gap-2">
                        <button type="button" class="btn-secondary" @click="close()">Cancel</button>
                        <button type="submit" class="btn-action-primary-admin inline-flex items-center gap-1.5 disabled:opacity-50" :disabled="busy || !valid()">
                            <svg x-show="busy" class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path></svg>
                            <span x-text="busy ? 'Saving…' : (mode === 'edit' ? 'Save changes' : 'Create API user')"></span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    function kycApiForm(cfg) {
        const IPV4 = /^(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}$/;
        const isIp = (s) => IPV4.test(s) || (/^[0-9a-f:.]+$/i.test(s) && s.includes(':') && s.split('::').length <= 2 && s.length <= 45);
        return {
            clients: cfg.clients, storeUrl: cfg.storeUrl,
            show: false, busy: false, mode: 'create', client: {},
            name: '', username: '', usernameTouched: false,
            pwMode: 'generate', password: '', pwShow: false,
            ips: [], ipDraft: '', ipError: '', ipFocus: false,
            errors: cfg.errors || {},
            init() {
                if (!cfg.open) return;
                const [mode, id] = cfg.open.split(':');
                this.openFor({ mode, id: Number(id) }, cfg.old);
            },
            openFor(detail, old = null) {
                const c = detail.mode === 'edit' ? this.clients[detail.id] : null;
                if (detail.mode === 'edit' && !c) return;
                this.mode = c ? 'edit' : 'create';
                this.client = c || {};
                this.name = old ? old.name : (c ? c.name : '');
                this.username = old ? old.username : (c ? c.username : '');
                this.usernameTouched = !!c || !!old;
                this.ips = old ? old.allowed_ips.split(/[\s,]+/).filter(Boolean) : (c ? [...c.ips] : []);
                this.pwMode = old ? (old.generate ? 'generate' : (this.errors.password ? 'type' : (c ? 'keep' : 'generate'))) : (c ? 'keep' : 'generate');
                this.password = ''; this.pwShow = false; this.ipDraft = ''; this.ipError = ''; this.busy = false;
                if (!old) this.errors = {};
                this.show = true;
                document.body.classList.add('overflow-hidden');
                this.$nextTick(() => this.$refs.name.focus());
            },
            close() {
                if (this.busy) return;
                this.show = false;
                document.body.classList.remove('overflow-hidden');
            },
            err(field) { return this.errors[field] || ''; },
            pwOptions() {
                return this.mode === 'edit'
                    ? [{ value: 'keep', label: 'Keep current' }, { value: 'generate', label: 'Generate new' }, { value: 'type', label: 'Type new' }]
                    : [{ value: 'generate', label: 'Generate' }, { value: 'type', label: 'Type my own' }];
            },
            suggestUsername() {
                if (this.usernameTouched) return;
                this.username = this.name.toLowerCase().trim().replace(/[^a-z0-9._-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 50);
            },
            usernameOk() { return /^[a-z0-9._-]{3,50}$/.test(this.username); },
            addIps(text) {
                const parts = String(text).split(/[\s,;]+/).map(s => s.trim().toLowerCase()).filter(Boolean);
                const bad = parts.filter(p => !isIp(p));
                parts.filter(isIp).forEach(p => { if (!this.ips.includes(p)) this.ips.push(p); });
                this.ipDraft = bad.join(' ');
                this.ipError = bad.length ? 'Not a valid IP address: ' + bad.join(', ') : '';
            },
            valid() {
                return this.name.trim() !== '' && this.usernameOk() && this.ips.length > 0 && !this.ipError
                    && (this.pwMode !== 'type' || this.password.length >= 12);
            },
            submit(e) {
                if (this.ipDraft.trim()) this.addIps(this.ipDraft);
                if (!this.valid()) { e.preventDefault(); return; }
                this.busy = true;
            },
        };
    }
</script>
