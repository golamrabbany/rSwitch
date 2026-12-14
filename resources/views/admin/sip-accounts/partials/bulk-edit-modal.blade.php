{{-- SIP Accounts → Bulk Edit modal. Selection comes from sipSelect() via the sip-bulk-modal event. --}}
@php
    $bulkFilters = collect(request()->only(\App\Support\SipAccountListFilters::KEYS))->filter(fn ($v) => $v !== null && $v !== '')->all();
    $isSuper = auth()->user()->isSuperAdmin();
    $bulkCodecs = array_values(array_filter(array_map('trim', explode(',', (string) \App\Models\SystemSetting::get('default_codec_allow', 'ulaw,alaw,g729')))));
@endphp
<div x-data="sipBulkModal()" @sip-bulk-modal.window="open($event.detail)">
    <div x-show="show" x-cloak class="relative z-50">
        <div x-show="show" x-transition.opacity class="fixed inset-0 bg-gray-900/50 backdrop-blur-sm"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4" @click="show = false">
            <div x-show="show" x-transition class="relative bg-white rounded-xl shadow-2xl w-full max-w-lg max-h-[90vh] flex flex-col" @click.stop>

                <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 flex-shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-indigo-100 flex items-center justify-center">
                            <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/></svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Bulk Edit SIP Accounts</h3>
                            <p class="text-sm text-gray-500">Only the settings you change are applied. Live calls are not touched.</p>
                        </div>
                    </div>
                    <button type="button" @click="show = false" class="rounded-lg p-2 text-gray-400 hover:text-gray-500 hover:bg-gray-100">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <form method="POST" action="{{ route('admin.sip-accounts.bulk-edit') }}" class="flex flex-col min-h-0 flex-1"
                      @submit="if (!confirmText()) { $event.preventDefault(); return; } submitting = true">
                    @csrf
                    <input type="hidden" name="mode" :value="mode">
                    <template x-if="mode === 'selected'">
                        <div><template x-for="id in ids" :key="id"><input type="hidden" name="ids[]" :value="id"></template></div>
                    </template>
                    @foreach($bulkFilters as $k => $v)
                        <input type="hidden" name="filters[{{ $k }}]" value="{{ $v }}">
                    @endforeach

                    <div class="px-6 py-4 space-y-5 overflow-y-auto flex-1 min-h-0">
                        {{-- Which accounts --}}
                        <div>
                            <label class="form-label">SIP accounts</label>
                            <div class="space-y-2">
                                <label class="flex items-center gap-2 text-sm" :class="ids.length ? 'cursor-pointer' : 'opacity-50'">
                                    <input type="radio" value="selected" x-model="mode" :disabled="!ids.length" class="text-indigo-600">
                                    <span>Selected (<span x-text="ids.length"></span>)</span>
                                </label>
                                <label class="flex items-center gap-2 text-sm cursor-pointer">
                                    <input type="radio" value="filter" x-model="mode" class="text-indigo-600">
                                    <span>All matching the current filter ({{ number_format($sipAccounts->total()) }})</span>
                                </label>
                                <label class="flex items-center gap-2 text-sm cursor-pointer">
                                    <input type="radio" value="range" x-model="mode" class="text-indigo-600">
                                    <span>Range of SIP numbers</span>
                                </label>
                            </div>
                            <div x-show="mode === 'range'" x-cloak class="mt-2">
                                <div class="grid grid-cols-2 gap-3">
                                    <input type="text" name="range_from" x-model="rangeFrom" @input.debounce.400ms="countRange()" :disabled="mode !== 'range'"
                                           inputmode="numeric" maxlength="20" placeholder="From, e.g. 09603100000" class="form-input font-mono">
                                    <input type="text" name="range_to" x-model="rangeTo" @input.debounce.400ms="countRange()" :disabled="mode !== 'range'"
                                           inputmode="numeric" maxlength="20" placeholder="To, e.g. 09603101999" class="form-input font-mono">
                                </div>
                                <p class="form-hint" :class="rangeError ? 'text-red-600' : ''"
                                   x-text="rangeError || (rangeCount === null ? 'Both numbers with the same number of digits.' : (rangeCount.toLocaleString() + ' SIP account(s) in this range'))"></p>
                            </div>
                            <p x-show="mode === 'filter'" class="form-hint">{{ $bulkFilters ? 'Filter: ' . collect($bulkFilters)->map(fn ($v, $k) => str_replace('_', ' ', $k) . ' = ' . ($k === 'reseller_id' ? ($resellers->firstWhere('id', $v)?->name ?? $v) : ($k === 'client_id' ? ($selectedClient->name ?? $v) : $v)))->implode(', ') : 'No filter — this is every SIP account you can manage.' }}</p>
                        </div>

                        {{-- Channels --}}
                        <div class="grid grid-cols-2 gap-4 items-end">
                            <div>
                                <label class="form-label">Channels</label>
                                <input type="number" name="max_channels" x-model="channels" min="1" max="300" placeholder="No change" class="form-input">
                            </div>
                            <p class="text-xs text-gray-500 pb-2">Leave empty to keep each account's value.</p>
                        </div>

                        {{-- Account channels --}}
                        <div class="grid grid-cols-2 gap-4 items-end">
                            <div>
                                <label class="form-label">Account channels</label>
                                <input type="number" name="account_max_channels" x-model="accountChannels" min="1" max="1000" placeholder="No change" class="form-input">
                            </div>
                            <p class="text-xs text-gray-500 pb-2">Client account limit: all its SIP accounts together. Set on the accounts that own the selection.</p>
                        </div>

                        {{-- Status --}}
                        <div class="border border-gray-200 rounded-lg">
                            <div class="flex items-center justify-between gap-3 px-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-gray-900">Status</p>
                                    <p class="text-xs text-gray-500">Suspended or disabled accounts cannot register or call</p>
                                </div>
                                <select name="status" x-model="status" class="form-input w-32 py-1.5 text-sm">
                                    <option value="">No change</option>
                                    <option value="active">Active</option>
                                    <option value="suspended">Suspended</option>
                                    <option value="disabled">Disabled</option>
                                </select>
                            </div>
                            <p x-show="status === 'suspended' || status === 'disabled'" x-cloak class="px-3 pb-2.5 text-xs text-amber-700">
                                Registered phones of these accounts are signed out at once. Calls in progress continue.
                            </p>
                        </div>

                        {{-- Codecs --}}
                        <div class="border border-gray-200 rounded-lg">
                            <div class="flex items-center justify-between gap-3 px-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-gray-900">Codecs</p>
                                    <p class="text-xs text-gray-500">Audio codecs the phones may use</p>
                                </div>
                                <select x-model="codecsOn" class="form-input w-32 py-1.5 text-sm">
                                    <option value="">No change</option>
                                    <option value="1">Set to…</option>
                                </select>
                            </div>
                            <div x-show="codecsOn === '1'" x-cloak class="px-3 pb-3 border-t border-gray-100 pt-3">
                                <div class="flex flex-wrap gap-2">
                                    @foreach($bulkCodecs as $codec)
                                        <button type="button" @click="toggleCodec('{{ $codec }}')"
                                            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg border text-sm font-medium transition-all duration-150 cursor-pointer"
                                            :class="codecs.includes('{{ $codec }}')
                                                ? 'bg-indigo-50 border-indigo-300 text-indigo-700 ring-1 ring-indigo-200'
                                                : 'bg-white border-gray-200 text-gray-600 hover:border-gray-300 hover:bg-gray-50'">
                                            <span class="font-mono">{{ $codec }}</span>
                                        </button>
                                    @endforeach
                                </div>
                                <template x-if="codecsOn === '1'">
                                    <div><template x-for="c in codecs" :key="c"><input type="hidden" name="codec_allow[]" :value="c"></template></div>
                                </template>
                                <p class="form-hint mt-2" :class="codecs.length ? '' : 'text-red-600'" x-text="codecs.length ? 'Phones pick up the new list on their next call.' : 'Pick at least one codec.'"></p>
                            </div>
                        </div>

                        {{-- Toggles --}}
                        @php
                            $toggles = [
                                'allow_p2p' => ['Allow P2P Calls', 'Calls between SIP accounts on the switch'],
                                'allow_recording' => ['Allow Call Recording', 'Record calls of these accounts'],
                            ];
                            if ($isSuper) {
                                $toggles['random_caller_id'] = ['Random Caller ID', "Outgoing caller ID from the reseller's number pool"];
                            }
                        @endphp
                        <div class="divide-y divide-gray-100 border border-gray-200 rounded-lg">
                            @foreach($toggles as $field => [$label, $hint])
                                <div class="flex items-center justify-between gap-3 px-3 py-2.5">
                                    <div>
                                        <p class="text-sm font-medium text-gray-900">{{ $label }}</p>
                                        <p class="text-xs text-gray-500">{{ $hint }}</p>
                                    </div>
                                    <select name="{{ $field }}" x-model="t.{{ $field }}" class="form-input w-32 py-1.5 text-sm">
                                        <option value="">No change</option>
                                        <option value="1">On</option>
                                        <option value="0">Off</option>
                                    </select>
                                </div>
                            @endforeach
                        </div>

                        {{-- Call forwarding --}}
                        <div class="border border-gray-200 rounded-lg">
                            <div class="flex items-center justify-between gap-3 px-3 py-2.5">
                                <div>
                                    <p class="text-sm font-medium text-gray-900">Call Forwarding</p>
                                    <p class="text-xs text-gray-500">Forward incoming calls</p>
                                </div>
                                <select name="forward" x-model="forward" class="form-input w-32 py-1.5 text-sm">
                                    <option value="">No change</option>
                                    <option value="enable">Enable</option>
                                    <option value="disable">Disable</option>
                                </select>
                            </div>
                            <div x-show="forward === 'enable'" x-cloak class="px-3 pb-3 space-y-3 border-t border-gray-100 pt-3">
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="form-label">Forward Type</label>
                                        <select name="call_forward_type" class="form-input" :disabled="forward !== 'enable'">
                                            <option value="cfnr">No Reply (CFNR)</option>
                                            <option value="cfu">Unconditional (CFU)</option>
                                            <option value="cfb">Busy (CFB)</option>
                                            <option value="cfnr_cfb">No Reply + Busy</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label class="form-label">Ring Timeout (s)</label>
                                        <input type="number" name="call_forward_timeout" value="20" min="5" max="120" class="form-input" :disabled="forward !== 'enable'">
                                    </div>
                                </div>
                                <div>
                                    <label class="form-label">Destination</label>
                                    <div class="grid grid-cols-2 gap-2 mb-2">
                                        <label class="flex items-center justify-center py-2 rounded-lg border-2 cursor-pointer text-sm font-medium"
                                               :class="destType === 'route' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 text-gray-500'">
                                            <input type="radio" name="call_forward_dest_type" value="route" x-model="destType" class="sr-only" :disabled="forward !== 'enable'"> Route (own number)
                                        </label>
                                        <label class="flex items-center justify-center py-2 rounded-lg border-2 cursor-pointer text-sm font-medium"
                                               :class="destType === 'number' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 text-gray-500'">
                                            <input type="radio" name="call_forward_dest_type" value="number" x-model="destType" class="sr-only" :disabled="forward !== 'enable'"> One number
                                        </label>
                                    </div>
                                    <input x-show="destType === 'number'" type="text" name="call_forward_destination" x-model="destination"
                                           :disabled="forward !== 'enable' || destType !== 'number'"
                                           class="form-input font-mono" placeholder="SIP account or mobile number">
                                    <p x-show="destType === 'route'" class="form-hint">Each account forwards its own number via the routing rules.</p>
                                    <p x-show="destType === 'number'" class="form-hint text-amber-700">Every selected account will forward to this same number, billed to each account's owner.</p>
                                </div>
                            </div>
                        </div>

                        <div class="p-3 rounded-lg bg-gray-50 text-xs text-gray-500">
                            Takes effect on the next call of each account. Calls in progress keep their current settings.
                            Status and codec changes are sent to the switch at once.
                            @unless($isSuper) Random Caller ID can be changed by a super admin only. @endunless
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-3 px-6 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex-shrink-0">
                        <button type="button" @click="show = false" class="btn-secondary">Cancel</button>
                        <button type="submit" :disabled="!canSubmit"
                                class="inline-flex items-center px-4 py-2 text-sm font-medium rounded-lg text-white bg-indigo-600 hover:bg-indigo-700"
                                :class="canSubmit ? '' : 'opacity-50 cursor-not-allowed'">
                            <span x-text="submitting ? 'Saving...' : 'Apply to ' + count + ' account(s)'"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
var _pageSipIds = @json($sipAccounts->pluck('id')->values());
var _sipTotal = {{ (int) $sipAccounts->total() }};

function sipSelect() {
    return {
        ids: [],
        allMatching: false,
        get pageAll() { return _pageSipIds.length > 0 && _pageSipIds.every(id => this.ids.includes(id)); },
        togglePage(on) { this.ids = on ? _pageSipIds.slice() : []; this.allMatching = false; },
        clear() { this.ids = []; this.allMatching = false; },
        openBulk() {
            window.dispatchEvent(new CustomEvent('sip-bulk-modal', { detail: {
                ids: this.ids.slice(),
                mode: this.allMatching || !this.ids.length ? 'filter' : 'selected',
            } }));
        },
    };
}

function sipBulkModal() {
    return {
        show: false, mode: 'selected', ids: [], submitting: false,
        channels: '', t: { allow_p2p: '', allow_recording: '', random_caller_id: '' },
        forward: '', destType: 'route', destination: '',
        accountChannels: '', status: '', codecsOn: '', codecs: [],
        rangeFrom: '', rangeTo: '', rangeCount: null, rangeError: '', _rangeSeq: 0,
        open(d) {
            Object.assign(this, { ids: d.ids, mode: d.mode, submitting: false, channels: '',
                t: { allow_p2p: '', allow_recording: '', random_caller_id: '' }, forward: '', destType: 'route', destination: '',
                accountChannels: '', status: '', codecsOn: '', codecs: @json($bulkCodecs),
                rangeFrom: '', rangeTo: '', rangeCount: null, rangeError: '' });
            this.show = true;
        },
        toggleCodec(c) {
            const i = this.codecs.indexOf(c);
            if (i > -1) { this.codecs.splice(i, 1); } else { this.codecs.push(c); }
        },
        get count() {
            if (this.mode === 'range') return this.rangeCount || 0;
            return this.mode === 'filter' ? _sipTotal : this.ids.length;
        },
        countRange() {
            const f = this.rangeFrom.trim(), t = this.rangeTo.trim();
            this.rangeCount = null; this.rangeError = '';
            if (!f || !t) return;
            if (!/^[0-9]{3,20}$/.test(f) || !/^[0-9]{3,20}$/.test(t)) { this.rangeError = 'Digits only.'; return; }
            if (f.length !== t.length) { this.rangeError = 'From and To must have the same number of digits.'; return; }
            if (t < f) { this.rangeError = 'To must not be lower than From.'; return; }
            const seq = ++this._rangeSeq;
            fetch(@js(route('admin.sip-accounts.bulk-edit.count')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token()) },
                body: JSON.stringify({ mode: 'range', range_from: f, range_to: t }),
            }).then(r => r.ok ? r.json() : Promise.reject(r))
              .then(d => { if (seq === this._rangeSeq) this.rangeCount = d.count; })
              .catch(() => { if (seq === this._rangeSeq) this.rangeError = 'Could not count this range.'; });
        },
        get changed() {
            return this.channels !== '' || Object.values(this.t).some(v => v !== '') || this.forward !== ''
                || this.accountChannels !== '' || this.status !== '' || this.codecsOn === '1';
        },
        get canSubmit() {
            if (this.submitting || !this.count || !this.changed) return false;
            if (this.forward === 'enable' && this.destType === 'number' && !this.destination.trim()) return false;
            if (this.codecsOn === '1' && !this.codecs.length) return false;
            return true;
        },
        confirmText() {
            // Switching accounts off always asks; other big edits get one plain confirmation.
            if (this.status === 'suspended' || this.status === 'disabled') {
                return window.confirm(this.count + ' SIP account(s) will be ' + this.status + ' and their phones signed out. Continue?');
            }
            return this.count < 100 || window.confirm('Apply these changes to ' + this.count + ' SIP accounts?');
        },
    };
}
</script>
@endpush
