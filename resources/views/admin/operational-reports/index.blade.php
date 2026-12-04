<x-admin-layout>
    <x-slot name="header">Operational Reports</x-slot>

    @php
        $periodLabels = ['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days'];
        $periodNoun = ['today' => 'today', 'yesterday' => 'yesterday', '7d' => 'in 7 days'][$period];
        $t = $report['totals'];
    @endphp

    {{-- One component: the live feed (active calls) and the period figures share it. --}}
    <div x-data="opsDashboard()">

    <div class="page-header-row">
        <div>
            <h2 class="page-title">Operational Reports</h2>
            <p class="page-subtitle">Real-time call monitoring and statistics</p>
        </div>
        <div class="page-actions flex items-center gap-3">
            <span class="inline-flex items-center gap-1.5 text-xs text-gray-500" :title="connected ? 'Live call feed connected' : 'Live call feed reconnecting'">
                <span class="w-1.5 h-1.5 rounded-full" :class="connected ? 'bg-emerald-500' : 'bg-gray-300'"></span>
                <span x-text="connected ? 'Live' : 'Connecting…'">Connecting…</span>
            </span>
            <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs bg-white">
                @foreach($periodLabels as $key => $label)
                    <a href="{{ route('admin.operational-reports.index', $key === 'today' ? [] : ['period' => $key]) }}"
                       class="px-3 py-2 font-medium {{ $loop->first ? '' : 'border-l' }} {{ $period === $key ? 'bg-indigo-600 text-white' : 'text-gray-600 hover:bg-gray-50' }}">{{ $label }}</a>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Stats (each opens the calls behind it) --}}
    <div class="mb-5" style="display:grid; grid-template-columns: repeat(6, 1fr); gap:1rem;">
        <a href="{{ route('admin.operational-reports.active') }}" class="stat-card hover:border-indigo-300 transition-colors">
            <div class="stat-icon bg-emerald-100"><svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value text-emerald-600 tabular-nums" x-text="num(stats.total)">{{ $activeCalls }}</p>
                <p class="stat-label">Live Calls <span class="text-gray-400" x-show="connected" x-text="'· ' + stats.answered + ' talking'"></span></p>
            </div>
        </a>
        <a href="{{ $report['links']['calls'] }}" class="stat-card hover:border-indigo-300 transition-colors">
            <div class="stat-icon bg-indigo-100"><svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="num(totals.total_calls)">{{ number_format($t['total_calls']) }}</p>
                <p class="stat-label">Calls {{ $periodNoun }}</p>
            </div>
        </a>
        <a href="{{ $report['links']['answered'] }}" class="stat-card hover:border-indigo-300 transition-colors">
            <div class="stat-icon bg-emerald-100"><svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value text-emerald-600 tabular-nums" x-text="num(totals.answered_calls)">{{ number_format($t['answered_calls']) }}</p>
                <p class="stat-label">Answered</p>
            </div>
        </a>
        <div class="stat-card">
            <div class="stat-icon" :class="totals.asr >= 50 ? 'bg-emerald-100' : 'bg-amber-100'"><svg class="w-6 h-6" :class="totals.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" :class="totals.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" x-text="totals.asr + '%'">{{ $t['asr'] }}%</p>
                <p class="stat-label">ASR</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-blue-100"><svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="mmss(totals.acd)">{{ sprintf('%d:%02d', intdiv($t['acd'], 60), $t['acd'] % 60) }}</p>
                <p class="stat-label">ACD</p>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-icon bg-indigo-100"><svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>
            <div class="stat-content">
                <p class="stat-value tabular-nums" x-text="num(Math.round(totals.minutes))">{{ number_format($t['minutes'], 0) }}</p>
                <p class="stat-label">Minutes</p>
            </div>
        </div>
    </div>

    {{-- Quick Navigation --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
        <a href="{{ route('admin.operational-reports.active') }}" class="group bg-white rounded-lg border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-md transition-all flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-emerald-100 flex items-center justify-center flex-shrink-0 group-hover:bg-emerald-500 group-hover:text-white transition-colors">
                <svg class="w-5 h-5 text-emerald-600 group-hover:text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900 group-hover:text-indigo-600">Active Calls</p>
                <p class="text-xs text-gray-500"><span x-text="num(stats.total)">{{ $activeCalls }}</span> live</p>
            </div>
        </a>
        <a href="{{ route('admin.operational-reports.inbound') }}" class="group bg-white rounded-lg border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-md transition-all flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-blue-100 flex items-center justify-center flex-shrink-0 group-hover:bg-blue-500 transition-colors">
                <svg class="w-5 h-5 text-blue-600 group-hover:text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 8l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2M5 3a2 2 0 00-2 2v1c0 8.284 6.716 15 15 15h1a2 2 0 002-2v-3.28a1 1 0 00-.684-.948l-4.493-1.498a1 1 0 00-1.21.502l-1.13 2.257a11.042 11.042 0 01-5.516-5.517l2.257-1.128a1 1 0 00.502-1.21L9.228 3.683A1 1 0 008.279 3H5z"/></svg>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900 group-hover:text-indigo-600">Inbound</p>
                <p class="text-xs text-gray-500"><span x-text="num(totals.inbound)">{{ number_format($t['inbound']) }}</span> {{ $periodNoun }}</p>
            </div>
        </a>
        <a href="{{ route('admin.operational-reports.outbound') }}" class="group bg-white rounded-lg border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-md transition-all flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-purple-100 flex items-center justify-center flex-shrink-0 group-hover:bg-purple-500 transition-colors">
                <svg class="w-5 h-5 text-purple-600 group-hover:text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900 group-hover:text-indigo-600">Outbound</p>
                <p class="text-xs text-gray-500"><span x-text="num(totals.outbound)">{{ number_format($t['outbound']) }}</span> {{ $periodNoun }}</p>
            </div>
        </a>
        <a href="{{ route('admin.operational-reports.p2p') }}" class="group bg-white rounded-lg border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-md transition-all flex items-center gap-3">
            <div class="w-10 h-10 rounded-lg bg-amber-100 flex items-center justify-center flex-shrink-0 group-hover:bg-amber-500 transition-colors">
                <svg class="w-5 h-5 text-amber-600 group-hover:text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
            </div>
            <div class="flex-1 min-w-0">
                <p class="text-sm font-semibold text-gray-900 group-hover:text-indigo-600">P2P Calls</p>
                <p class="text-xs text-gray-500"><span x-text="num(totals.p2p)">{{ number_format($t['p2p']) }}</span> {{ $periodNoun }}</p>
            </div>
        </a>
    </div>

    {{-- Reports Navigation --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-5">
        @foreach([
            ['admin.operational-reports.summary', 'Call Summary', 'Combined stats', 'indigo', 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
            ['admin.operational-reports.hourly', 'Hourly', 'Hour breakdown', 'blue', 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z'],
            ['admin.operational-reports.daily', 'Daily', 'Day-by-day', 'amber', 'M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z'],
            ['admin.operational-reports.monthly', 'Monthly', 'Month trends', 'emerald', 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
        ] as [$route, $title, $sub, $color, $icon])
            <a href="{{ route($route) }}" class="group bg-white rounded-lg border border-gray-200 p-4 hover:border-indigo-300 hover:shadow-md transition-all flex items-center gap-3">
                <div class="w-10 h-10 rounded-lg bg-{{ $color }}-100 flex items-center justify-center flex-shrink-0 group-hover:bg-{{ $color }}-500 transition-colors">
                    <svg class="w-5 h-5 text-{{ $color }}-600 group-hover:text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="{{ $icon }}"/></svg>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-semibold text-gray-900 group-hover:text-indigo-600">{{ $title }}</p>
                    <p class="text-xs text-gray-500">{{ $sub }}</p>
                </div>
            </a>
        @endforeach
    </div>

    {{-- Trend: answered vs not answered (one axis; total and ASR in the tooltip) --}}
    <div class="bg-white rounded-xl border border-gray-200 mb-5">
        <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
            <span class="text-sm font-semibold text-gray-900">{{ $period === '7d' ? 'Calls per day' : 'Calls per hour' }} <span class="font-normal text-gray-400">&middot; click a bar to see its calls</span></span>
            <span class="flex items-center gap-4 text-xs text-gray-500">
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm" style="background:#6366f1"></span>Answered</span>
                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm" style="background:#f59e0b"></span>Not answered</span>
                <span class="text-gray-400 tabular-nums" x-text="(live ? 'Updated ' : 'As of ') + updatedAt"></span>
            </span>
        </div>
        <div class="px-4 py-3" style="height:220px">
            <canvas id="dashChart" role="img" aria-label="Answered and not answered calls over the period"></canvas>
        </div>
    </div>

    {{-- Main Content --}}
    <div class="grid grid-cols-12 gap-6">
        {{-- Active Calls: live from the switch --}}
        <div class="col-span-12 lg:col-span-8">
            <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <h3 class="font-semibold text-gray-900 text-sm">Active Calls</h3>
                        <span class="text-xs text-gray-500 tabular-nums" x-show="connected" x-cloak>
                            <span class="inline-flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span><span x-text="stats.answered"></span> talking</span>
                            <span class="inline-flex items-center gap-1 ml-2"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span><span x-text="stats.ringing"></span> ringing</span>
                        </span>
                    </div>
                    <a href="{{ route('admin.operational-reports.active') }}" class="text-xs text-indigo-600 hover:text-indigo-500 font-medium">View all <span x-show="calls.length > 10" x-text="num(calls.length)"></span></a>
                </div>

                <table class="w-full text-sm" x-show="calls.length > 0" x-cloak>
                    <thead>
                        <tr class="border-b border-gray-200">
                            @foreach([['call_flow', 'Type'], ['caller', 'Caller'], ['callee', 'Callee'], ['client', 'Client'], ['secs', 'Duration'], ['trunk', 'Trunk']] as [$key, $label])
                                <th class="px-3 py-2 text-left text-xs font-semibold uppercase tracking-wider cursor-pointer select-none hover:text-gray-700"
                                    :class="sortKey === '{{ $key }}' ? 'text-gray-800' : 'text-gray-500'" @click="sortBy('{{ $key }}')">
                                    {{ $label }}<span class="ml-0.5" x-text="sortKey === '{{ $key }}' ? (sortDir === 'asc' ? '↑' : '↓') : ''"></span>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(c, i) in shownCalls" :key="c.linked_id">
                            <tr class="hover:bg-indigo-50/50 transition-all border-b border-gray-100" :class="i % 2 ? 'bg-gray-50/50' : 'bg-white'">
                                <td class="px-3 py-2">
                                    <span class="inline-flex items-center gap-1 text-xs font-medium" :class="c.call_flow === 'inbound' ? 'text-blue-700' : 'text-purple-700'">
                                        <span class="w-1.5 h-1.5 rounded-full" :class="c.call_flow === 'inbound' ? 'bg-blue-500' : 'bg-purple-500'"></span>
                                        <span x-text="c.call_flow === 'inbound' ? 'IN' : 'OUT'"></span>
                                    </span>
                                </td>
                                <td class="px-3 py-2 font-mono text-gray-900 truncate" style="max-width:9rem" x-text="c.caller"></td>
                                <td class="px-3 py-2 font-mono text-gray-900 truncate" style="max-width:9rem" x-text="c.callee"></td>
                                <td class="px-3 py-2 text-gray-600 text-xs truncate" style="max-width:8rem" x-text="c.client || '—'"></td>
                                <td class="px-3 py-2 tabular-nums">
                                    <span x-show="c.state === 'answered'" class="inline-flex items-center gap-1 text-emerald-600 font-medium text-xs">
                                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span><span x-text="mmss(secs(c))"></span>
                                    </span>
                                    <span x-show="c.state !== 'answered'" class="inline-flex items-center gap-1 text-amber-600 font-medium text-xs">
                                        <span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span>Ringing
                                    </span>
                                </td>
                                <td class="px-3 py-2 text-gray-600 text-xs truncate" style="max-width:8rem" x-text="c.trunk || '—'"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>

                <div class="py-10 text-center" x-show="calls.length === 0">
                    <svg class="w-10 h-10 text-gray-300 mx-auto mb-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
                    <p class="text-sm text-gray-500" x-text="connected ? 'No active calls' : 'Connecting to the switch…'">Connecting to the switch…</p>
                    <p class="text-xs text-gray-400" x-show="connected">All lines are idle</p>
                </div>
            </div>
        </div>

        {{-- Sidebar --}}
        <div class="col-span-12 lg:col-span-4 space-y-4">
            @foreach([['top_sip_accounts', 'Top SIP Accounts', 'indigo'], ['top_trunks', 'Top Trunks', 'amber']] as [$key, $title, $color])
                <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
                    <div class="px-4 py-2.5 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="font-semibold text-gray-900 text-sm">{{ $title }}</h3>
                        <span class="text-xs text-gray-400">calls &middot; ASR</span>
                    </div>
                    <div class="divide-y divide-gray-100">
                        <template x-for="(item, i) in {{ $key }}" :key="item.url">
                            <a :href="item.url" class="px-4 py-2.5 flex items-center gap-2 hover:bg-gray-50 group" title="Open these calls in CDR">
                                <span class="w-5 h-5 rounded-full bg-{{ $color }}-100 text-{{ $color }}-600 text-xs font-bold flex items-center justify-center" x-text="i + 1"></span>
                                <span class="flex-1 text-sm text-gray-900 group-hover:text-indigo-600 truncate" x-text="item.name"></span>
                                <span class="text-xs font-semibold text-gray-700 tabular-nums" x-text="num(item.total)"></span>
                                <span class="text-xs tabular-nums w-12 text-right" :class="item.asr >= 50 ? 'text-emerald-600' : 'text-amber-600'" x-text="item.asr + '%'"></span>
                            </a>
                        </template>
                        <div class="p-4 text-center" x-show="{{ $key }}.length === 0"><p class="text-xs text-gray-400">No activity {{ $periodNoun }}</p></div>
                    </div>
                </div>
            @endforeach

            {{-- Breakdown --}}
            <div class="bg-white rounded-xl border border-gray-200 overflow-hidden">
                <div class="px-4 py-2.5 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900 text-sm">Breakdown &middot; {{ $periodLabels[$period] }}</h3>
                </div>
                <div class="p-4 space-y-2 text-sm">
                    <div class="flex items-center justify-between"><span class="text-gray-500">Inbound</span><span class="font-semibold text-blue-600 tabular-nums" x-text="num(totals.inbound)">{{ number_format($t['inbound']) }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-gray-500">Outbound</span><span class="font-semibold text-purple-600 tabular-nums" x-text="num(totals.outbound)">{{ number_format($t['outbound']) }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-gray-500">P2P</span><span class="font-semibold text-gray-700 tabular-nums" x-text="num(totals.p2p)">{{ number_format($t['p2p']) }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-gray-500">Transit</span><span class="font-semibold text-gray-700 tabular-nums" x-text="num(totals.transit)">{{ number_format($t['transit']) }}</span></div>
                    <div class="flex items-center justify-between"><span class="text-gray-500">Failed</span><span class="font-semibold text-red-500 tabular-nums" x-text="num(totals.failed_calls)">{{ number_format($t['failed_calls']) }}</span></div>
                </div>
            </div>
        </div>
    </div>

    </div>

    @push('scripts')
    {{-- Same pinned, SRI-checked Chart.js build as the Quality report. --}}
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"
            integrity="sha384-9nhczxUqK87bcKHh20fSQcTGD4qq5GhayNYSYWqwBkINBhOfQLg/P5HG5lF1urn4"
            crossorigin="anonymous"></script>
    <script>
    function opsDashboard() {
        // Kept out of Alpine's reactive state: a Proxy-wrapped Chart.js instance or
        // WebSocket misbehaves (every chart update recurses through the proxy).
        var chart = null, ws = null, timer = null;
        var REFRESH_MS = 60000;
        var WS_URL = (location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/ws/live-calls';
        var nf = new Intl.NumberFormat('en-US');

        return {
            // Period figures (refreshed every minute while the period is today).
            totals: @json($report['totals']),
            series: @json($report['series']),
            top_sip_accounts: @json($report['top_sip_accounts']),
            top_trunks: @json($report['top_trunks']),
            live: @json($report['live']),
            updatedAt: @json($report['updated_at']),

            // Live calls, straight from the switch's call feed.
            connected: false,
            calls: [],
            stats: { total: {{ (int) $activeCalls }}, answered: 0, ringing: 0 },
            now: Date.now(),
            sortKey: 'secs',
            sortDir: 'desc',

            init() {
                this.drawChart();
                this.connect();
                setInterval(() => { this.now = Date.now(); }, 1000);
                setInterval(() => { if (ws && ws.readyState === WebSocket.OPEN) ws.send('ping'); }, 25000);
                if (this.live) this.schedule();
                document.addEventListener('visibilitychange', () => {
                    if (!document.hidden && this.live) this.refresh();
                });
            },

            // --- live feed -------------------------------------------------------------
            connect() {
                ws = new WebSocket(WS_URL);
                ws.onopen = () => { this.connected = true; };
                ws.onclose = () => { this.connected = false; setTimeout(() => this.connect(), 5000); };
                ws.onmessage = (event) => {
                    var d = JSON.parse(event.data);
                    if (d.stats) this.stats = d.stats;
                    if (d.type === 'snapshot') {
                        this.calls = (d.calls || []).map((c) => this.stamp(c));
                    } else if ((d.type === 'call_start' || d.type === 'call_answered') && d.call) {
                        var c = this.stamp(d.call);
                        var i = this.calls.findIndex((x) => x.linked_id === c.linked_id);
                        if (i >= 0) this.calls.splice(i, 1, c); else this.calls.push(c);
                    } else if (d.type === 'call_end') {
                        this.calls = this.calls.filter((x) => x.linked_id !== d.linked_id);
                    }
                };
            },
            // Talk time counts up from the browser's own clock: the engine sends seconds
            // since answer, so server/browser clock differences do not matter.
            stamp(c) {
                c._answeredAt = c.state === 'answered' ? Date.now() - (c.duration || 0) * 1000 : null;
                return c;
            },
            secs(c) { return c._answeredAt ? Math.max(0, Math.floor((this.now - c._answeredAt) / 1000)) : 0; },
            get shownCalls() {
                var k = this.sortKey, dir = this.sortDir === 'asc' ? 1 : -1, self = this;
                var val = function (c) { return k === 'secs' ? (c.state === 'answered' ? self.secs(c) : -1) : String(c[k] || ''); };
                return this.calls.slice().sort(function (a, b) {
                    var x = val(a), y = val(b);
                    return (x > y ? 1 : x < y ? -1 : 0) * dir;
                }).slice(0, 10);
            },
            sortBy(key) {
                if (this.sortKey === key) { this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc'; return; }
                this.sortKey = key;
                this.sortDir = key === 'secs' ? 'desc' : 'asc';
            },

            // --- period figures ----------------------------------------------------------
            schedule() {
                clearTimeout(timer);
                timer = setTimeout(() => this.refresh(), REFRESH_MS);
            },
            async refresh() {
                if (document.hidden) { this.schedule(); return; }
                try {
                    var res = await fetch(location.href, { headers: { 'Accept': 'application/json' } });
                    if (res.ok) {
                        var d = await res.json();
                        this.totals = d.totals;
                        this.series = d.series;
                        this.top_sip_accounts = d.top_sip_accounts;
                        this.top_trunks = d.top_trunks;
                        this.updatedAt = d.updated_at;
                        this.drawChart();
                    }
                } catch (e) { /* network blip: keep the last figures, retry next tick */ }
                this.schedule();
            },

            num(n) { return nf.format(n || 0); },
            mmss(s) { return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },

            drawChart() {
                var el = document.getElementById('dashChart');
                if (!el || typeof Chart === 'undefined') return;
                var self = this;
                var labels = this.series.map(function (p) { return p.label; });
                var answered = this.series.map(function (p) { return p.answered; });
                var failed = this.series.map(function (p) { return p.total - p.answered; });
                if (chart) {
                    chart.data.labels = labels;
                    chart.data.datasets[0].data = answered;
                    chart.data.datasets[1].data = failed;
                    chart.update('none');
                    return;
                }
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
                            legend: { display: false },
                            tooltip: {
                                callbacks: {
                                    label: function (ctx) { return ' ' + ctx.dataset.label + ': ' + nf.format(ctx.parsed.y); },
                                    footer: function (items) {
                                        var p = self.series[items[0].dataIndex];
                                        return p && p.total ? 'Total ' + nf.format(p.total) + ' · ASR ' + p.asr + '%' : '';
                                    }
                                }
                            }
                        },
                        scales: {
                            x: { stacked: true, grid: { display: false }, ticks: { color: '#6b7280', font: { size: 11 }, maxRotation: 0, autoSkip: true } },
                            y: { stacked: true, beginAtZero: true, border: { display: false }, grid: { color: '#f3f4f6' }, ticks: { color: '#6b7280', font: { size: 11 }, precision: 0 } }
                        },
                        onClick: function (evt, els) {
                            var p = els.length ? self.series[els[0].index] : null;
                            if (p && p.url) window.location.href = p.url;
                        },
                        onHover: function (evt, els) {
                            var p = els.length ? self.series[els[0].index] : null;
                            evt.native.target.style.cursor = p && p.url ? 'pointer' : 'default';
                        }
                    }
                });
            }
        };
    }
    </script>
    @endpush
</x-admin-layout>
