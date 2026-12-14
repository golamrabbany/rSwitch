{{-- Move to Reseller modal (Client Accounts). Selection comes from clientSelect() via the move-modal event. --}}
@php
    $moveFilters = collect(request()->only(\App\Support\UserListFilters::KEYS))->except('role')->filter(fn ($v) => $v !== null && $v !== '')->all();
@endphp
<div x-data="moveModal()" @move-modal.window="open($event.detail)">
    <div x-show="show" x-cloak class="relative z-50">
        <div x-show="show" x-transition.opacity class="fixed inset-0 bg-gray-900/50 backdrop-blur-sm"></div>
        <div class="fixed inset-0 z-10 flex items-center justify-center p-4" @click="show = false">
            <div x-show="show" x-transition class="relative bg-white rounded-xl shadow-2xl w-full max-w-lg max-h-[90vh] flex flex-col" @click.stop>

                {{-- Header --}}
                <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 flex-shrink-0">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-indigo-100 flex items-center justify-center">
                            <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
                        </div>
                        <div>
                            <h3 class="text-lg font-semibold text-gray-900">Move to Reseller</h3>
                            <p class="text-sm text-gray-500">Live calls keep running. New calls use the new reseller.</p>
                        </div>
                    </div>
                    <button type="button" @click="show = false" class="rounded-lg p-2 text-gray-400 hover:text-gray-500 hover:bg-gray-100">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                <form method="POST" action="{{ route('admin.users.move') }}" class="flex flex-col min-h-0 flex-1" @submit="submitting = true">
                    @csrf
                    <input type="hidden" name="mode" :value="mode">
                    <template x-if="mode === 'selected'">
                        <div><template x-for="id in ids" :key="id"><input type="hidden" name="user_ids[]" :value="id"></template></div>
                    </template>
                    @foreach($moveFilters as $k => $v)
                        <input type="hidden" name="filters[{{ $k }}]" value="{{ $v }}">
                    @endforeach
                    <input type="hidden" name="target" :value="target">
                    <input type="hidden" name="rate_group_id" :value="rateMode === 'change' ? rateGroupId : ''">
                    <input type="hidden" name="accept_warnings" :value="accepted ? 1 : 0">

                    <div class="px-6 py-4 space-y-5 overflow-y-auto flex-1 min-h-0">
                        {{-- 1. Which clients --}}
                        <div>
                            <label class="form-label">Clients</label>
                            <div class="space-y-2">
                                <label class="flex items-center gap-2 text-sm" :class="ids.length ? 'cursor-pointer' : 'opacity-50'">
                                    <input type="radio" value="selected" x-model="mode" :disabled="!ids.length" @change="refresh()" class="text-indigo-600">
                                    <span>Selected clients (<span x-text="ids.length"></span>)</span>
                                </label>
                                <label class="flex items-center gap-2 text-sm cursor-pointer">
                                    <input type="radio" value="filter" x-model="mode" @change="refresh()" class="text-indigo-600">
                                    <span>All clients matching the current filter ({{ number_format($users->total()) }})</span>
                                </label>
                            </div>
                            <p x-show="mode === 'filter'" class="form-hint">{{ $moveFilters ? 'Filter: ' . collect($moveFilters)->map(fn ($v, $k) => str_replace('_', ' ', $k) . ' = ' . ($k === 'parent_id' ? ($resellers->firstWhere('id', $v)?->name ?? $v) : $v))->implode(', ') : 'No filter — this is every client you can manage.' }}</p>
                        </div>

                        {{-- 2. Destination --}}
                        <div>
                            <label class="form-label">Move to</label>
                            <select x-model="target" @change="loadRateGroups()" class="form-input">
                                <option value="">Select reseller...</option>
                                @if(auth()->user()->isSuperAdmin())
                                    <option value="direct">Direct (no reseller)</option>
                                @endif
                                @foreach($resellers as $r)
                                    <option value="{{ $r->id }}">{{ $r->name }}</option>
                                @endforeach
                            </select>
                            <p x-show="resellerRateGroup" class="form-hint">Reseller's rate group: <span class="font-medium" x-text="resellerRateGroup"></span></p>
                        </div>

                        {{-- 3. Rate group --}}
                        <div x-show="target">
                            <label class="form-label">Client rate group</label>
                            <div class="grid grid-cols-2 gap-3 mb-2">
                                <label class="flex items-center justify-center py-2 rounded-lg border-2 cursor-pointer text-sm font-medium"
                                       :class="rateMode === 'keep' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 text-gray-500'">
                                    <input type="radio" value="keep" x-model="rateMode" @change="refresh()" class="sr-only"> Keep current
                                </label>
                                <label class="flex items-center justify-center py-2 rounded-lg border-2 cursor-pointer text-sm font-medium"
                                       :class="rateMode === 'change' ? 'border-indigo-500 bg-indigo-50 text-indigo-700' : 'border-gray-200 text-gray-500'">
                                    <input type="radio" value="change" x-model="rateMode" @change="refresh()" class="sr-only"> Change to
                                </label>
                            </div>
                            <select x-show="rateMode === 'change'" x-model="rateGroupId" @change="refresh()" class="form-input">
                                <option value="">Select rate group...</option>
                                <template x-for="g in rateGroups" :key="g.id">
                                    <option :value="g.id" x-text="g.name + (g.type === 'reseller' ? ' (reseller)' : '')"></option>
                                </template>
                            </select>
                        </div>

                        {{-- 4. Checks --}}
                        <div x-show="loading" class="text-sm text-gray-500">Checking...</div>
                        <div x-show="error" class="p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700" x-text="error"></div>
                        <template x-if="check && !loading">
                            <div class="space-y-3">
                                <div class="p-3 bg-gray-50 rounded-lg text-sm">
                                    <p class="font-medium text-gray-900">
                                        <span x-text="check.count"></span> client(s) → <span x-text="check.target"></span>
                                    </p>
                                    <p class="text-xs text-gray-500 mt-1" x-show="check.from.length">
                                        From: <span x-text="check.from.map(f => f.name + ' (' + f.count + ')').join(', ')"></span>
                                    </p>
                                    <p class="text-xs text-gray-500 mt-1" x-show="check.already > 0">
                                        <span x-text="check.already"></span> already there — skipped.
                                    </p>
                                </div>
                                <template x-for="b in check.blockers"><div class="p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700" x-text="b"></div></template>
                                <template x-for="w in check.warnings"><div class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-sm text-amber-800" x-text="w"></div></template>
                                <label x-show="check.warnings.length && !check.blockers.length" class="flex items-start gap-2 text-sm text-gray-700 cursor-pointer">
                                    <input type="checkbox" x-model="accepted" class="rounded border-gray-300 text-amber-600 mt-0.5">
                                    <span>I understand the warnings above — move anyway.</span>
                                </label>
                                <ul class="text-xs text-gray-500 space-y-1 list-disc pl-4">
                                    <template x-for="i in check.info"><li x-text="i"></li></template>
                                </ul>
                            </div>
                        </template>
                    </div>

                    <div class="flex items-center justify-end gap-3 px-6 py-4 bg-gray-50 border-t border-gray-100 rounded-b-xl flex-shrink-0">
                        <button type="button" @click="show = false" class="btn-secondary">Cancel</button>
                        <button type="submit" :disabled="!canSubmit"
                                class="inline-flex items-center px-4 py-2 text-sm font-medium rounded-lg text-white bg-indigo-600 hover:bg-indigo-700"
                                :class="canSubmit ? '' : 'opacity-50 cursor-not-allowed'">
                            <span x-text="submitting ? 'Moving...' : (check ? 'Move ' + check.count + ' client(s)' : 'Move')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
var _pageClientIds = @json($users->pluck('id')->values());
var _moveFilters = @json((object) $moveFilters);

function clientSelect() {
    return {
        ids: [],
        allMatching: false,
        get pageAll() { return _pageClientIds.length > 0 && _pageClientIds.every(id => this.ids.includes(id)); },
        togglePage(on) { this.ids = on ? _pageClientIds.slice() : []; this.allMatching = false; },
        clear() { this.ids = []; this.allMatching = false; },
        openMove() {
            window.dispatchEvent(new CustomEvent('move-modal', { detail: {
                ids: this.ids.slice(),
                mode: this.allMatching || !this.ids.length ? 'filter' : 'selected',
            } }));
        },
    };
}

function moveModal() {
    return {
        show: false, mode: 'selected', ids: [],
        target: '', rateMode: 'keep', rateGroupId: '', rateGroups: [], resellerRateGroup: null,
        check: null, loading: false, error: '', accepted: false, submitting: false, seq: 0,
        open(d) {
            Object.assign(this, { ids: d.ids, mode: d.mode, target: '', rateMode: 'keep', rateGroupId: '',
                rateGroups: [], resellerRateGroup: null, check: null, error: '', accepted: false, submitting: false });
            this.show = true;
        },
        get canSubmit() {
            return !this.submitting && !this.loading && this.check && this.check.count > 0
                && !this.check.blockers.length && (!this.check.warnings.length || this.accepted);
        },
        headers() {
            return { 'Content-Type': 'application/json', 'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content };
        },
        async loadRateGroups() {
            this.rateGroupId = ''; this.rateGroups = []; this.resellerRateGroup = null;
            if (!this.target) { this.check = null; return; }
            const r = await fetch('{{ route('admin.users.move.rate-groups') }}?target=' + encodeURIComponent(this.target), { headers: this.headers() });
            if (r.ok) { const j = await r.json(); this.rateGroups = j.groups; this.resellerRateGroup = j.reseller_rate_group; }
            this.refresh();
        },
        async refresh() {
            this.check = null; this.error = ''; this.accepted = false;
            if (!this.target || (this.rateMode === 'change' && !this.rateGroupId)) return;
            const seq = ++this.seq;
            this.loading = true;
            try {
                const r = await fetch('{{ route('admin.users.move.preview') }}', {
                    method: 'POST', headers: this.headers(),
                    body: JSON.stringify({
                        mode: this.mode, user_ids: this.ids, filters: _moveFilters, target: this.target,
                        rate_group_id: this.rateMode === 'change' ? Number(this.rateGroupId) : null,
                    }),
                });
                const j = await r.json();
                if (seq !== this.seq) return;
                if (!r.ok) { this.error = j.message || 'Check failed.'; return; }
                this.check = j;
            } catch (e) {
                if (seq === this.seq) this.error = 'Check failed: ' + e.message;
            } finally {
                if (seq === this.seq) this.loading = false;
            }
        },
    };
}
</script>
@endpush
