<x-admin-layout>
    <x-slot name="header">Hourly Summary</x-slot>

    {{-- Page Header --}}
    <div class="page-header-row">
        <div class="flex items-center gap-4">
            <div class="w-12 h-12 rounded-xl bg-gradient-to-br from-indigo-400 to-indigo-500 flex items-center justify-center shadow-lg shadow-indigo-200">
                <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
            </div>
            <div>
                <h2 class="page-title">Hourly Summary</h2>
                <p class="page-subtitle">Hour-by-hour call breakdown</p>
            </div>
        </div>
        <div class="page-actions">
            <a href="{{ route('admin.operational-reports.hourly.export', request()->query()) }}" class="btn-action-secondary">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                </svg>
                Export
            </a>
            <a href="{{ route('admin.operational-reports.index') }}" class="btn-action-secondary">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                </svg>
                Back
            </a>
        </div>
    </div>

    {{-- Quick ranges (keep every other filter) --}}
    @php
        $today = \Carbon\Carbon::today();
        $presets = [
            'Today' => [$today, $today],
            'Yesterday' => [$today->copy()->subDay(), $today->copy()->subDay()],
            'Last 7 days' => [$today->copy()->subDays(6), $today],
            'This month' => [$today->copy()->startOfMonth(), $today],
        ];
    @endphp
    <div class="flex items-center gap-1 mb-2 text-xs">
        @foreach($presets as $label => [$from, $to])
            @php $active = $dateFrom->isSameDay($from) && $dateTo->isSameDay($to); @endphp
            <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except(['date_from', 'date_to']), ['date_from' => $from->toDateString(), 'date_to' => $to->toDateString()])) }}"
               class="px-3 py-1.5 rounded-lg font-medium {{ $active ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-gray-100' }}">{{ $label }}</a>
        @endforeach
    </div>

    {{-- Filter Bar --}}
    <div class="filter-card mb-3">
        <form method="GET" class="space-y-3">
            {{-- Row 1: Date + Trunk + Direction + Disposition --}}
            <div class="flex items-center gap-3">
                <input type="date" name="date_from" value="{{ request('date_from', $dateFrom->format('Y-m-d')) }}" class="form-input text-sm flex-1">
                <input type="date" name="date_to" value="{{ request('date_to', $dateTo->format('Y-m-d')) }}" class="form-input text-sm flex-1">
                <select name="trunk_id" class="filter-select flex-1">
                    <option value="">All Trunks</option>
                    @foreach($trunks as $trunk)
                        <option value="{{ $trunk->id }}" {{ request('trunk_id') == $trunk->id ? 'selected' : '' }}>{{ $trunk->name }}</option>
                    @endforeach
                </select>
                <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs flex-shrink-0">
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_type'), [])) }}" class="px-3 py-2 font-medium {{ !request('call_type') ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">All</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_type'), ['call_type' => 'regular'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_type') === 'regular' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Regular</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_type'), ['call_type' => 'broadcast'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_type') === 'broadcast' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Broadcast</a>
                </div>
                <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs flex-shrink-0">
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('disposition'), [])) }}" class="px-3 py-2 font-medium {{ !request('disposition') ? 'bg-gray-800 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">All</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('disposition'), ['disposition' => 'ANSWERED'])) }}" class="px-3 py-2 font-medium border-l {{ request('disposition') === 'ANSWERED' ? 'bg-emerald-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Answered</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('disposition'), ['disposition' => 'NO ANSWER'])) }}" class="px-3 py-2 font-medium border-l {{ request('disposition') === 'NO ANSWER' ? 'bg-amber-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">No Answer</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('disposition'), ['disposition' => 'FAILED'])) }}" class="px-3 py-2 font-medium border-l {{ request('disposition') === 'FAILED' ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Failed</a>
                </div>
            </div>

            {{-- Row 2: Type + Reseller + Client + Buttons --}}
            <div class="flex items-center gap-3">
                <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs flex-shrink-0">
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_flow'), [])) }}" class="px-2.5 py-2 font-medium {{ !request('call_flow') ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">All</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_flow'), ['call_flow' => 'trunk_to_sip'])) }}" class="px-2.5 py-2 font-medium border-l {{ request('call_flow') === 'trunk_to_sip' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Inbound</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_flow'), ['call_flow' => 'sip_to_trunk'])) }}" class="px-2.5 py-2 font-medium border-l {{ request('call_flow') === 'sip_to_trunk' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Outbound</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_flow'), ['call_flow' => 'sip_to_sip'])) }}" class="px-2.5 py-2 font-medium border-l {{ request('call_flow') === 'sip_to_sip' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">P2P</a>
                    <a href="{{ route('admin.operational-reports.hourly', array_merge(request()->except('call_flow'), ['call_flow' => 'trunk_to_trunk'])) }}" class="px-2.5 py-2 font-medium border-l {{ request('call_flow') === 'trunk_to_trunk' ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Transit</a>
                </div>
                {{-- Reseller --}}
                <div class="relative flex-1" x-data="resellerFilter()" @click.away="open = false">
                    <input type="hidden" name="reseller_id" :value="selectedId">
                    <div class="relative">
                        <input type="text" x-model="query" @focus="open = true" @click="open = true" @input="open = true; selectedId = ''" placeholder="All Resellers" class="form-input text-sm pr-8" autocomplete="off">
                        <button type="button" x-show="query" x-cloak @click="selectedId = ''; query = ''" class="absolute right-2 top-1/2 -translate-y-1/2 p-0.5 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-400 hover:text-gray-600">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                    <div x-show="open && filtered.length > 0" x-cloak class="absolute z-20 mt-1 w-full bg-white rounded-lg border border-gray-200 shadow-lg max-h-48 overflow-y-auto">
                        <button type="button" @click="selectedId = ''; query = ''; open = false" class="w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 text-gray-500">All Resellers</button>
                        <template x-for="r in filtered" :key="r.id">
                            <button type="button" @click="selectedId = String(r.id); query = r.name; open = false" class="w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <div class="w-6 h-6 rounded-full bg-indigo-100 flex items-center justify-center flex-shrink-0">
                                        <span class="text-xs font-medium text-indigo-600" x-text="r.name.substring(0, 1).toUpperCase()"></span>
                                    </div>
                                    <span class="font-medium text-gray-900" x-text="r.name"></span>
                                </div>
                                <span class="text-xs text-gray-400" x-text="r.email"></span>
                            </button>
                        </template>
                    </div>
                </div>

                {{-- Client --}}
                <div class="relative flex-1" x-data="clientFilter()" @click.away="open = false">
                    <input type="hidden" name="user_id" :value="selectedId">
                    <div class="relative">
                        <input type="text" x-model="query" @focus="open = true" @click="open = true" @input="open = true; selectedId = ''" placeholder="All Clients" class="form-input text-sm pr-8" autocomplete="off">
                        <button type="button" x-show="query" x-cloak @click="selectedId = ''; query = ''" class="absolute right-2 top-1/2 -translate-y-1/2 p-0.5 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-400 hover:text-gray-600">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                        </button>
                    </div>
                    <div x-show="open && filtered.length > 0" x-cloak class="absolute z-20 mt-1 w-full bg-white rounded-lg border border-gray-200 shadow-lg max-h-48 overflow-y-auto">
                        <button type="button" @click="selectedId = ''; query = ''; open = false" class="w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 text-gray-500">All Clients</button>
                        <template x-for="c in filtered" :key="c.id">
                            <button type="button" @click="selectedId = String(c.id); query = c.name; open = false" class="w-full px-3 py-2 text-left text-sm hover:bg-indigo-50 flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <div class="w-6 h-6 rounded-full bg-sky-100 flex items-center justify-center flex-shrink-0">
                                        <span class="text-xs font-medium text-sky-600" x-text="c.name.substring(0, 1).toUpperCase()"></span>
                                    </div>
                                    <span class="font-medium text-gray-900" x-text="c.name"></span>
                                </div>
                                <span class="text-xs text-gray-400" x-text="c.email"></span>
                            </button>
                        </template>
                    </div>
                </div>

                {{-- Buttons --}}
                <button type="submit" class="btn-search-admin">
                    <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                    Search
                </button>
                @if(request()->hasAny(['reseller_id', 'user_id', 'trunk_id', 'disposition', 'call_flow', 'call_type', 'date_from', 'date_to']))
                    <a href="{{ route('admin.operational-reports.hourly') }}" class="btn-clear">Clear</a>
                @endif
            </div>
        </form>
    </div>

    @push('scripts')
    <script>
    var _resellers = @json($resellers->map(function ($r) { return ['id' => $r->id, 'name' => $r->name, 'email' => $r->email]; }));
    var _clients = @json($clients->map(function ($c) { return ['id' => $c->id, 'name' => $c->name, 'email' => $c->email]; }));

    function resellerFilter() {
        return {
            open: false, query: '', selectedId: '{{ request('reseller_id') }}', filtered: _resellers.slice(0, 5),
            init() {
                if (this.selectedId) { var f = _resellers.find(function(r) { return String(r.id) === String(this.selectedId); }.bind(this)); if (f) this.query = f.name; }
                this.$watch('query', function(val) { if (!val) { this.filtered = _resellers.slice(0, 5); return; } var q = val.toLowerCase(); this.filtered = _resellers.filter(function(r) { return r.name.toLowerCase().indexOf(q) > -1 || r.email.toLowerCase().indexOf(q) > -1; }).slice(0, 5); }.bind(this));
            }
        }
    }
    function clientFilter() {
        return {
            open: false, query: '', selectedId: '{{ request('user_id') }}', filtered: _clients.slice(0, 5),
            init() {
                if (this.selectedId) { var f = _clients.find(function(c) { return String(c.id) === String(this.selectedId); }.bind(this)); if (f) this.query = f.name; }
                this.$watch('query', function(val) { if (!val) { this.filtered = _clients.slice(0, 5); return; } var q = val.toLowerCase(); this.filtered = _clients.filter(function(c) { return c.name.toLowerCase().indexOf(q) > -1 || c.email.toLowerCase().indexOf(q) > -1; }).slice(0, 5); }.bind(this));
            }
        }
    }
    </script>
    @endpush

    {{-- Everything below reads one dataset, so a live refresh updates cards, chart and table together. --}}
    <div x-data="hourlyReport()">

    {{-- Stats Cards --}}
    <div class="mb-5" style="display:grid; grid-template-columns: repeat(6, 1fr); gap:1rem;">
        <div class="stat-card">
            <div class="stat-icon bg-indigo-100">
                <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="num(totals.total_calls)">{{ number_format($report['totals']['total_calls']) }}</p>
                <p class="stat-label">Total Calls</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-emerald-100">
                <svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value text-emerald-600 tabular-nums" x-text="num(totals.answered_calls)">{{ number_format($report['totals']['answered_calls']) }}</p>
                <p class="stat-label">Answered</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-red-100">
                <svg class="w-6 h-6 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M10 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2m7-2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value text-red-500 tabular-nums" x-text="num(totals.failed_calls)">{{ number_format($report['totals']['failed_calls']) }}</p>
                <p class="stat-label">Failed</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon" :class="totals.asr >= 50 ? 'bg-emerald-100' : 'bg-amber-100'">
                <svg class="w-6 h-6" :class="totals.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" :class="totals.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" x-text="totals.asr + '%'">{{ $report['totals']['asr'] }}%</p>
                <p class="stat-label">ASR</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-blue-100">
                <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="mmss(totals.acd)">{{ sprintf('%d:%02d', intdiv($report['totals']['acd'], 60), $report['totals']['acd'] % 60) }}</p>
                <p class="stat-label">ACD</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-indigo-100">
                <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="num(Math.round(totals.minutes))">{{ number_format($report['totals']['minutes'], 0) }}</p>
                <p class="stat-label">Minutes</p>
            </div>
        </div>
    </div>

    {{-- Trend: answered vs not answered per hour (one axis; ASR and ACD live in the tooltip) --}}
    <div class="bg-white rounded-xl border border-gray-200 mb-4">
        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <span class="text-sm font-medium text-gray-700">Calls per hour</span>
            <span class="flex items-center gap-4 text-xs text-gray-500">
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm" style="background:#6366f1"></span>Answered</span>
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm" style="background:#f59e0b"></span>Not answered</span>
            </span>
        </div>
        <div class="px-4 py-3" style="height:220px">
            <canvas id="hourlyChart" aria-label="Answered and not answered calls per hour; the table below has the same numbers" role="img"></canvas>
        </div>
    </div>

    {{-- Data Table --}}
    <div class="bg-white rounded-xl border border-gray-200 overflow-hidden mb-6">
        <div class="px-4 py-3 bg-gray-50 border-b border-gray-200 flex items-center justify-between gap-3">
            <span class="text-sm text-gray-600">
                Hourly breakdown for
                @if($dateFrom->isSameDay($dateTo))
                    <span class="font-semibold">{{ $dateFrom->format('M d, Y') }}</span>
                    <span class="text-gray-400">&middot; click an hour to see its calls</span>
                @else
                    <span class="font-semibold">{{ $dateFrom->format('M d, Y') }}</span> &mdash; <span class="font-semibold">{{ $dateTo->format('M d, Y') }}</span>
                    <span class="text-gray-400">&middot; each hour summed over all days</span>
                @endif
            </span>
            <span class="flex items-center gap-3 text-xs text-gray-500">
                <template x-if="live">
                    <button type="button" @click="toggleAuto()" class="inline-flex items-center gap-1.5 hover:text-gray-700" :title="auto ? 'Pause live updates' : 'Resume live updates'">
                        <span class="w-1.5 h-1.5 rounded-full" :class="auto ? 'bg-emerald-500' : 'bg-gray-300'"></span>
                        <span x-text="auto ? 'Live' : 'Paused'"></span>
                        <span class="text-gray-400 tabular-nums" x-text="'· updated ' + updatedAt"></span>
                    </button>
                </template>
                <template x-if="!live">
                    <span class="text-gray-400 tabular-nums" x-text="'Updated ' + updatedAt"></span>
                </template>
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-gray-200">
                        <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider" width="40">SL</th>
                        @foreach([['hour', 'Hour', 'left'], ['total_calls', 'Total Calls', 'right'], ['answered_calls', 'Answered', 'right'], ['failed_calls', 'Failed', 'right'], ['asr', 'ASR%', 'right'], ['acd', 'ACD', 'right'], ['minutes', 'Minutes', 'right']] as [$key, $label, $align])
                            <th class="px-3 py-2 text-{{ $align }} text-xs font-semibold uppercase tracking-wider cursor-pointer select-none hover:text-gray-700"
                                :class="sortKey === '{{ $key }}' ? 'text-gray-800' : 'text-gray-500'"
                                @click="sortBy('{{ $key }}')"
                                :aria-sort="sortKey === '{{ $key }}' ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'">
                                {{ $label }}<span class="ml-0.5" x-text="sortKey === '{{ $key }}' ? (sortDir === 'asc' ? '↑' : '↓') : ''"></span>
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, i) in sorted" :key="row.hour">
                        <tr class="hover:bg-indigo-50/50 transition-all border-b border-gray-100"
                            :class="[i % 2 ? 'bg-gray-50/50' : 'bg-white', row.total_calls === 0 ? 'text-gray-400' : '']">
                            <td class="px-3 py-2 text-gray-400 tabular-nums text-center" x-text="i + 1"></td>
                            <td class="px-3 py-2 font-medium tabular-nums">
                                <template x-if="row.drill_url">
                                    <a :href="row.drill_url" class="text-gray-900 hover:text-indigo-600 hover:underline" x-text="row.label" title="Open these calls in CDR"></a>
                                </template>
                                <template x-if="!row.drill_url">
                                    <span :class="row.total_calls > 0 ? 'text-gray-900' : ''" x-text="row.label"></span>
                                </template>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums" :class="row.total_calls > 0 ? 'font-medium' : ''" x-text="num(row.total_calls)"></td>
                            <td class="px-3 py-2 text-right tabular-nums" :class="row.answered_calls > 0 ? 'text-emerald-600' : ''" x-text="num(row.answered_calls)"></td>
                            <td class="px-3 py-2 text-right tabular-nums" :class="row.failed_calls > 0 ? 'text-red-500' : ''" x-text="num(row.failed_calls)"></td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                <span x-show="row.total_calls > 0" class="font-medium" :class="row.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" x-text="row.asr + '%'"></span>
                                <span x-show="row.total_calls === 0">&mdash;</span>
                            </td>
                            <td class="px-3 py-2 text-right text-gray-600 tabular-nums" x-text="row.acd > 0 ? mmss(row.acd) : '—'"></td>
                            <td class="px-3 py-2 text-right tabular-nums" x-text="row.minutes.toFixed(1)"></td>
                        </tr>
                    </template>
                </tbody>
                <tfoot>
                    <tr class="bg-gray-50 font-bold border-t border-gray-200">
                        <td class="px-3 py-2"></td>
                        <td class="px-3 py-2">Totals</td>
                        <td class="px-3 py-2 text-right tabular-nums" x-text="num(totals.total_calls)"></td>
                        <td class="px-3 py-2 text-right text-emerald-600 tabular-nums" x-text="num(totals.answered_calls)"></td>
                        <td class="px-3 py-2 text-right text-red-500 tabular-nums" x-text="num(totals.failed_calls)"></td>
                        <td class="px-3 py-2 text-right tabular-nums"><span :class="totals.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" x-text="totals.asr + '%'"></span></td>
                        <td class="px-3 py-2 text-right text-gray-600 tabular-nums" x-text="totals.acd > 0 ? mmss(totals.acd) : '—'"></td>
                        <td class="px-3 py-2 text-right tabular-nums" x-text="totals.minutes.toFixed(1)"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    </div>

    @push('scripts')
    {{-- Same pinned, SRI-checked Chart.js build as the Quality report. --}}
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"
            integrity="sha384-9nhczxUqK87bcKHh20fSQcTGD4qq5GhayNYSYWqwBkINBhOfQLg/P5HG5lF1urn4"
            crossorigin="anonymous"></script>
    <script>
    function hourlyReport() {
        // The chart lives outside Alpine's reactive state: wrapping a Chart.js
        // instance in a Proxy makes every chart update recurse through it.
        var chart = null;
        var timer = null;
        var REFRESH_MS = 60000;
        var nf = new Intl.NumberFormat('en-US');

        return {
            rows: @json($report['rows']),
            totals: @json($report['totals']),
            live: @json($report['live']),
            updatedAt: @json($report['updated_at']),
            auto: localStorage.getItem('hourlyAutoRefresh') !== 'off',
            sortKey: 'hour',
            sortDir: 'desc',   // newest hour first, as before

            init() {
                this.drawChart();
                if (this.live) this.schedule();
                // Catch up at once when the tab comes back after being hidden.
                document.addEventListener('visibilitychange', () => {
                    if (!document.hidden && this.live && this.auto) this.refresh();
                });
            },

            get sorted() {
                var k = this.sortKey, dir = this.sortDir === 'asc' ? 1 : -1;
                return this.rows.slice().sort(function (a, b) {
                    return (a[k] - b[k]) * dir || (a.hour - b.hour) * dir;
                });
            },

            sortBy(key) {
                if (this.sortKey === key) {
                    this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
                } else {
                    this.sortKey = key;
                    this.sortDir = key === 'hour' ? 'asc' : 'desc';  // numbers: biggest first
                }
            },

            toggleAuto() {
                this.auto = !this.auto;
                localStorage.setItem('hourlyAutoRefresh', this.auto ? 'on' : 'off');
                if (this.auto) this.refresh();
            },

            schedule() {
                clearTimeout(timer);
                timer = setTimeout(() => this.refresh(), REFRESH_MS);
            },

            async refresh() {
                if (!this.auto || document.hidden) { this.schedule(); return; }
                try {
                    var res = await fetch(window.location.href, { headers: { 'Accept': 'application/json' } });
                    if (res.ok) {
                        var d = await res.json();
                        this.rows = d.rows;
                        this.totals = d.totals;
                        this.live = d.live;
                        this.updatedAt = d.updated_at;
                        this.drawChart();
                    }
                } catch (e) { /* network blip: keep the last numbers, try again next tick */ }
                if (this.live) this.schedule();
            },

            num(n) { return nf.format(n); },
            mmss(s) { return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },

            drawChart() {
                var el = document.getElementById('hourlyChart');
                if (!el || typeof Chart === 'undefined') return;
                var rows = this.rows;
                var labels = rows.map(function (r) { return String(r.hour).padStart(2, '0') + ':00'; });
                var answered = rows.map(function (r) { return r.answered_calls; });
                var failed = rows.map(function (r) { return r.total_calls - r.answered_calls; });

                if (chart) {
                    chart.data.labels = labels;
                    chart.data.datasets[0].data = answered;
                    chart.data.datasets[1].data = failed;
                    chart.update('none');
                    return;
                }
                var self = this;
                chart = new Chart(el, {
                    type: 'bar',
                    data: {
                        labels: labels,
                        datasets: [
                            { label: 'Answered', data: answered, backgroundColor: '#6366f1', borderRadius: 3, borderSkipped: false, borderColor: '#ffffff', borderWidth: { top: 1 } },
                            { label: 'Not answered', data: failed, backgroundColor: '#f59e0b', borderRadius: 3, borderSkipped: false, borderColor: '#ffffff', borderWidth: { bottom: 1 } }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: false,
                        interaction: { mode: 'index', intersect: false },
                        plugins: {
                            legend: { display: false },  // the legend is in the card header
                            tooltip: {
                                callbacks: {
                                    title: function (items) { var r = self.rows[items[0].dataIndex]; return r ? r.label : ''; },
                                    label: function (ctx) { return ' ' + ctx.dataset.label + ': ' + nf.format(ctx.parsed.y); },
                                    footer: function (items) {
                                        var r = self.rows[items[0].dataIndex];
                                        if (!r || !r.total_calls) return '';
                                        return 'Total ' + nf.format(r.total_calls) + ' · ASR ' + r.asr + '% · ACD ' + self.mmss(r.acd);
                                    }
                                }
                            }
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false }, ticks: { color: '#6b7280', font: { size: 11 }, maxRotation: 0, autoSkip: true } },
                            y: { stacked: true, beginAtZero: true, border: { display: false }, grid: { color: '#f3f4f6' }, ticks: { color: '#6b7280', font: { size: 11 }, precision: 0 } }
                        },
                        // Clicking a bar opens that hour's calls, like the table's hour link.
                        onClick: function (evt, elements) {
                            if (!elements.length) return;
                            var r = self.rows[elements[0].index];
                            if (r && r.drill_url) window.location.href = r.drill_url;
                        },
                        onHover: function (evt, elements) {
                            var r = elements.length ? self.rows[elements[0].index] : null;
                            evt.native.target.style.cursor = r && r.drill_url ? 'pointer' : 'default';
                        }
                    }
                });
            }
        };
    }
    </script>
    @endpush

</x-admin-layout>
