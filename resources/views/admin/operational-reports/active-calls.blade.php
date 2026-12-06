<x-admin-layout>
    <x-slot name="header">Active Calls</x-slot>

    {{-- Page Header --}}
    <div class="page-header-row">
        <div>
            <h2 class="page-title">Active Calls</h2>
            <p class="page-subtitle" id="page-subtitle">Real-time monitoring of {{ number_format($totalActive) }} ongoing calls</p>
        </div>
        <div class="page-actions">
            <button type="button" onclick="location.reload()" class="btn-action-secondary">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                Refresh
            </button>
            <a href="{{ route('admin.operational-reports.index') }}" class="btn-action-secondary">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                Back
            </a>
        </div>
    </div>

    {{-- Stats Cards (compact) --}}
    <div class="mb-4 grid grid-cols-5 gap-2">
        <div class="flex items-center gap-1.5 px-2 py-1.5 bg-white rounded-md border border-gray-200 min-w-0">
            <div class="w-6 h-6 rounded bg-emerald-100 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 10l4.553-2.276A1 1 0 0121 8.618v6.764a1 1 0 01-1.447.894L15 14M5 18h8a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v8a2 2 0 002 2z"/></svg>
            </div>
            <div class="flex items-baseline gap-1.5 min-w-0">
                <p class="text-base font-semibold text-emerald-600 leading-none tabular-nums" id="stat-total">{{ number_format($totalActive) }}</p>
                <p class="text-xs text-gray-500 truncate">Active</p>
            </div>
        </div>
        <div class="flex items-center gap-1.5 px-2 py-1.5 bg-white rounded-md border border-gray-200 min-w-0">
            <div class="w-6 h-6 rounded bg-emerald-100 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </div>
            <div class="flex items-baseline gap-1.5 min-w-0">
                <p class="text-base font-semibold text-gray-900 leading-none tabular-nums" id="stat-answered">{{ number_format($answeredCount) }}</p>
                <p class="text-xs text-gray-500 truncate">Answered</p>
            </div>
        </div>
        <div class="flex items-center gap-1.5 px-2 py-1.5 bg-white rounded-md border border-gray-200 min-w-0">
            <div class="w-6 h-6 rounded bg-amber-100 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/></svg>
            </div>
            <div class="flex items-baseline gap-1.5 min-w-0">
                <p class="text-base font-semibold text-amber-600 leading-none tabular-nums" id="stat-ringing">{{ number_format($ringingCount) }}</p>
                <p class="text-xs text-gray-500 truncate">Ringing</p>
            </div>
        </div>
        <div class="flex items-center gap-1.5 px-2 py-1.5 bg-white rounded-md border border-gray-200 min-w-0">
            <div class="w-6 h-6 rounded bg-blue-100 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 8l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2M5 3a2 2 0 00-2 2v1c0 8.284 6.716 15 15 15h1a2 2 0 002-2v-3.28a1 1 0 00-.684-.948l-4.493-1.498a1 1 0 00-1.21.502l-1.13 2.257a11.042 11.042 0 01-5.516-5.517l2.257-1.128a1 1 0 00.502-1.21L9.228 3.683A1 1 0 008.279 3H5z"/></svg>
            </div>
            <div class="flex items-baseline gap-1.5 min-w-0">
                <p class="text-base font-semibold text-gray-900 leading-none tabular-nums" id="stat-inbound">{{ number_format($inboundActive) }}</p>
                <p class="text-xs text-gray-500 truncate">Inbound</p>
            </div>
        </div>
        <div class="flex items-center gap-1.5 px-2 py-1.5 bg-white rounded-md border border-gray-200 min-w-0">
            <div class="w-6 h-6 rounded bg-purple-100 flex items-center justify-center shrink-0">
                <svg class="w-4 h-4 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/></svg>
            </div>
            <div class="flex items-baseline gap-1.5 min-w-0">
                <p class="text-base font-semibold text-gray-900 leading-none tabular-nums" id="stat-outbound">{{ number_format($outboundActive) }}</p>
                <p class="text-xs text-gray-500 truncate">Outbound</p>
            </div>
        </div>
    </div>

    {{-- Filter Bar --}}
    <div class="filter-card mb-3">
        <form method="GET" class="flex items-center gap-3">
            <div class="filter-search-box flex-1">
                <svg class="filter-search-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="Search caller or callee..." class="filter-input">
            </div>
            <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs flex-shrink-0">
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_flow'), [])) }}" class="px-3 py-2 font-medium {{ !request('call_flow') ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">All</a>
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_flow'), ['call_flow' => 'trunk_to_sip'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_flow') === 'trunk_to_sip' ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Inbound</a>
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_flow'), ['call_flow' => 'sip_to_trunk'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_flow') === 'sip_to_trunk' ? 'bg-purple-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Outbound</a>
            </div>
            <div class="flex items-center border border-gray-200 rounded-lg overflow-hidden text-xs flex-shrink-0">
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_state'), [])) }}" class="px-3 py-2 font-medium {{ !request('call_state') ? 'bg-gray-800 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">All</a>
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_state'), ['call_state' => 'answered'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_state') === 'answered' ? 'bg-emerald-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Answered</a>
                <a href="{{ route('admin.operational-reports.active', array_merge(request()->except('call_state'), ['call_state' => 'ringing'])) }}" class="px-3 py-2 font-medium border-l {{ request('call_state') === 'ringing' ? 'bg-amber-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50' }}">Ringing</a>
            </div>
            <button type="submit" class="btn-search-admin">
                <svg class="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                Search
            </button>
            @if(request()->hasAny(['search', 'call_flow', 'call_state']))
                <a href="{{ route('admin.operational-reports.active') }}" class="btn-clear">Clear</a>
            @endif
        </form>
    </div>

    {{-- Calls Table --}}
    <div id="calls-table" class="bg-white rounded-xl border border-gray-200 overflow-hidden {{ $calls->count() === 0 ? 'hidden' : '' }}">
        <div class="px-4 py-2 bg-gray-50 border-b border-gray-200 flex items-center justify-between">
            <span class="text-xs font-semibold text-gray-500 uppercase tracking-wider flex items-center gap-1.5">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"/></svg>
                <span id="calls-count">{{ $calls->count() }} Live Calls</span>
            </span>
            <div class="flex items-center gap-3 text-xs text-gray-400">
                <span class="flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Answered</span>
                <span class="flex items-center gap-1"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse"></span>Ringing</span>
            </div>
        </div>
        <table class="w-full text-sm">
            <thead>
                <tr class="border-b border-gray-200">
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider w-10">SL</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">SIP</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Client</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Caller</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Callee</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Start Time</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Duration</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Trunk</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Dir</th>
                    <th class="px-3 py-2 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                    @if(auth()->user()->isSuperAdmin() && (bool) \App\Models\SystemSetting::get('webrtc_listen_enabled', false))
                        <th class="px-3 py-2 text-left font-semibold text-gray-600">Listen</th>
                    @endif
                </tr>
            </thead>
            <tbody id="live-calls-tbody">
                @foreach ($calls as $call)
                    <tr class="{{ $loop->even ? 'bg-gray-50/50' : 'bg-white' }} hover:bg-indigo-50/50 transition-all border-b border-gray-100">
                        <td class="px-3 py-2 text-gray-400 tabular-nums">{{ $loop->iteration }}</td>
                        <td class="px-3 py-2">
                            @if($call->sipAccount)
                                <a href="{{ route('admin.sip-accounts.show', $call->sipAccount) }}" class="text-indigo-600 hover:text-indigo-500 font-mono text-xs">{{ $call->sipAccount->username }}</a>
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs text-gray-700">
                            @if($call->sipAccount && $call->sipAccount->user)
                                {{ Str::limit($call->sipAccount->user->name, 18) }}
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-2 font-mono text-gray-900 text-xs">{{ $call->caller }}</td>
                        <td class="px-3 py-2 font-mono text-gray-900 text-xs">{{ $call->callee }}</td>
                        <td class="px-3 py-2 text-xs text-gray-600 tabular-nums">{{ $call->call_start->format('H:i:s') }}</td>
                        <td class="px-3 py-2">
                            @if($call->call_state === 'answered')
                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-emerald-600 tabular-nums">
                                    <span class="relative flex h-2 w-2 shrink-0">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span>
                                    </span>
                                    {{ $call->call_start->diffForHumans(null, true) }}
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs italic text-amber-600">
                                    <span class="relative flex h-2 w-2 shrink-0">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2 w-2 bg-amber-500"></span>
                                    </span>
                                    Ringing…
                                </span>
                            @endif
                        </td>
                        <td class="px-3 py-2 text-xs text-gray-600">
                            @if($call->call_flow === 'trunk_to_sip' && $call->incomingTrunk)
                                {{ Str::limit($call->incomingTrunk->name, 15) }}
                            @elseif($call->call_flow === 'sip_to_trunk' && $call->outgoingTrunk)
                                {{ Str::limit($call->outgoingTrunk->name, 15) }}
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            @if($call->call_flow === 'trunk_to_sip')
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-blue-100 text-blue-700">IN</span>
                            @else
                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-purple-100 text-purple-700">OUT</span>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            @if($call->call_state === 'answered')
                                <span class="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Answered</span>
                            @elseif($call->call_state === 'ringing')
                                <span class="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse"></span>Ringing</span>
                            @else
                                <span class="inline-flex items-center gap-1 text-xs font-medium text-gray-500"><span class="w-1.5 h-1.5 rounded-full bg-gray-400 animate-pulse"></span>Processing</span>
                            @endif
                        </td>
                        @if(auth()->user()->isSuperAdmin())
                            <td class="px-3 py-2 text-gray-300 text-xs">—</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Empty State --}}
    <div id="empty-state" class="bg-white rounded-xl border border-gray-200 py-16 {{ $calls->count() > 0 ? 'hidden' : '' }}">
        <div class="text-center">
            <div class="w-20 h-20 mx-auto mb-4 rounded-full bg-gray-100 flex items-center justify-center">
                <svg class="w-10 h-10 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z"/>
                </svg>
            </div>
            <h3 class="text-base font-semibold text-gray-900 mb-1">No Active Calls</h3>
            <p class="text-gray-500 text-sm">Waiting for calls — updates appear instantly</p>
            <div class="mt-3 inline-flex items-center gap-2 text-xs text-gray-400">
                <span class="relative flex h-2 w-2">
                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-indigo-400 opacity-75"></span>
                    <span class="relative inline-flex rounded-full h-2 w-2 bg-indigo-500"></span>
                </span>
                Live monitoring active
            </div>
        </div>
    </div>

    {{-- Live Monitoring Connection Status --}}
    <div id="ws-status" class="fixed bottom-4 right-4 z-50 hidden">
        <div class="flex items-center gap-2 px-3 py-2 rounded-lg text-xs font-medium shadow-lg" id="ws-status-badge">
            <span class="w-2 h-2 rounded-full" id="ws-status-dot"></span>
            <span id="ws-status-text"></span>
        </div>
    </div>

    @php
        // Listening of any kind only when the server switch is on (default off), and
        // only for the super admin. On = WebRTC, classic as the in-modal fallback.
        $webrtcListen = auth()->user()->isSuperAdmin()
            && (bool) \App\Models\SystemSetting::get('webrtc_listen_enabled', false);
    @endphp
    <script>
        window.IS_SUPER_ADMIN = @json(auth()->user()->isSuperAdmin());
        window.LISTEN_ENABLED = @json($webrtcListen);
        window.WEBRTC_LISTEN_ENABLED = @json($webrtcListen);
        window.WEBRTC_LISTEN_URL = "{{ route('admin.active-calls.webrtc-listen') }}";
        window.LISTEN_TOKEN_URL = "{{ route('admin.active-calls.listen-token') }}";
        window.LISTEN_WORKLET_URL = "{{ asset('js/listen-worklet.js') }}?v={{ filemtime(public_path('js/listen-worklet.js')) }}";
        window.CSRF_TOKEN = "{{ csrf_token() }}";
    </script>

    @if(auth()->user()->isSuperAdmin())
    <div x-data="listenModal()" x-cloak
         @open-listen.window="open($event.detail)"
         :data-listen-mode="mode" :data-webrtc-state="rtcState" :data-webrtc-packets="rtcPackets">
        {{-- WebRTC listen plays here (receive-only; never captures the microphone). --}}
        <audio x-ref="rtcAudio" autoplay playsinline class="hidden"></audio>
        <div x-show="isOpen" x-cloak class="relative z-50" role="dialog" aria-modal="true"
             @keydown.escape.window="close()">
            <div x-show="isOpen" x-transition.opacity class="fixed inset-0 bg-gray-900/50 backdrop-blur-sm"></div>
            <div class="fixed inset-0 overflow-y-auto">
                <div class="flex min-h-full items-start justify-center p-4 pt-16" @click="close()">
                    <div x-show="isOpen" x-transition
                         @click.stop class="bg-white rounded-2xl shadow-xl w-full max-w-lg flex flex-col">
                        <div class="flex items-center justify-between px-6 py-4 border-b border-gray-100">
                            <div class="flex items-center gap-3">
                                <div class="w-9 h-9 rounded-lg bg-indigo-100 flex items-center justify-center">
                                    <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072M12 6.343a8 8 0 010 11.314M5 9v6h4l5 5V4L9 9H5z"/></svg>
                                </div>
                                <div>
                                    <h3 class="text-base font-semibold text-gray-900">Listen to live call</h3>
                                    <p class="text-xs text-gray-500" x-text="caller + '  →  ' + callee"></p>
                                </div>
                            </div>
                            <button @click="close()" class="rounded-lg p-2 text-gray-400 hover:text-gray-500 hover:bg-gray-100 transition-colors">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                            </button>
                        </div>
                        <div class="px-6 py-6">
                            <div class="flex items-center justify-between mb-4">
                                <span class="inline-flex items-center gap-2 text-sm font-medium"
                                      :class="playing ? 'text-emerald-600' : 'text-gray-500'">
                                    <span class="relative flex h-2.5 w-2.5" x-show="playing">
                                        <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span>
                                        <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-emerald-500"></span>
                                    </span>
                                    <span x-text="statusText"></span>
                                </span>
                                <span class="text-xs tabular-nums" x-show="mode === 'classic'"
                                      :class="bytesRecv > 0 ? 'text-gray-400' : 'text-amber-500'"
                                      x-text="bytesRecv > 0 ? (Math.round(bytesRecv/1024) + ' KB received') : 'waiting for audio…'"></span>
                                <span class="text-xs text-gray-400" x-show="mode === 'webrtc'">WebRTC</span>
                            </div>
                            <div class="grid grid-cols-3 gap-3" x-show="mode === 'webrtc'">
                                <div class="rounded-xl bg-gray-50 px-3 py-3">
                                    <p class="text-xs text-gray-500">Packets</p>
                                    <p class="text-lg font-semibold tabular-nums"
                                       :class="rtcPackets > 0 ? 'text-gray-900' : 'text-amber-500'" x-text="rtcPackets"></p>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-3">
                                    <p class="text-xs text-gray-500">Lost</p>
                                    <p class="text-lg font-semibold tabular-nums text-gray-900"
                                       x-text="rtcLost + (rtcPackets + rtcLost > 0 ? ' (' + (100 * rtcLost / (rtcPackets + rtcLost)).toFixed(1) + '%)' : '')"></p>
                                </div>
                                <div class="rounded-xl bg-gray-50 px-3 py-3">
                                    <p class="text-xs text-gray-500">Jitter</p>
                                    <p class="text-lg font-semibold tabular-nums text-gray-900" x-text="rtcJitterMs + ' ms'"></p>
                                </div>
                            </div>
                            <div x-show="showClassicFallback" class="mt-4 flex items-center justify-between gap-3 rounded-xl bg-amber-50 px-4 py-3">
                                <p class="text-xs text-amber-700">WebRTC is not connected.</p>
                                <button type="button" @click="useClassic()"
                                        class="rounded-lg bg-white px-3 py-1.5 text-xs font-medium text-amber-700 ring-1 ring-amber-200 hover:bg-amber-100">Use classic listen</button>
                            </div>
                            <div class="grid grid-cols-2 gap-5" x-show="mode === 'classic'">
                                <div>
                                    <p class="text-xs font-medium text-gray-500 mb-2 flex items-center gap-1.5">
                                        <span class="w-2 h-2 rounded-full bg-indigo-500"></span>Caller (Left)
                                    </p>
                                    <div class="flex items-end justify-center gap-[3px] h-24 rounded-xl bg-gray-50 px-2 py-2">
                                        <template x-for="i in 16" :key="'l'+i">
                                            <div class="flex-1 rounded-full bg-indigo-500 transition-all duration-100 ease-out"
                                                 style="min-width:3px" :style="`height:${barHeight(levelL, i)}%`"></div>
                                        </template>
                                    </div>
                                </div>
                                <div>
                                    <p class="text-xs font-medium text-gray-500 mb-2 flex items-center gap-1.5">
                                        <span class="w-2 h-2 rounded-full bg-emerald-500"></span>Callee (Right)
                                    </p>
                                    <div class="flex items-end justify-center gap-[3px] h-24 rounded-xl bg-gray-50 px-2 py-2">
                                        <template x-for="i in 16" :key="'r'+i">
                                            <div class="flex-1 rounded-full bg-emerald-500 transition-all duration-100 ease-out"
                                                 style="min-width:3px" :style="`height:${barHeight(levelR, i)}%`"></div>
                                        </template>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="flex items-center justify-between px-6 py-4 border-t border-gray-100">
                            <div>
                                <button x-show="!playing" @click="play()"
                                        class="inline-flex items-center gap-2 rounded-lg bg-emerald-500 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-600 transition-colors">
                                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20"><path d="M6.3 2.84A1 1 0 004.8 3.7v12.6a1 1 0 001.5.86l10.1-6.3a1 1 0 000-1.72L6.3 2.84z"/></svg>
                                    Play
                                </button>
                                <button x-show="playing" @click="stop()"
                                        class="inline-flex items-center gap-2 rounded-lg bg-amber-500 px-4 py-2 text-sm font-medium text-white hover:bg-amber-600 transition-colors">
                                    <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 20 20"><rect x="5" y="5" width="10" height="10" rx="1.5"/></svg>
                                    Stop
                                </button>
                            </div>
                            <button @click="close()" class="rounded-lg px-4 py-2 text-sm font-medium text-gray-600 hover:bg-gray-100">Close</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif

@push('scripts')
<script>
(function() {
    const WS_URL =(window.location.protocol === 'https:' ? 'wss://' : 'ws://') + window.location.host + '/ws/live-calls';
    let ws = null;
    let reconnectAttempts = 0;
    const maxReconnect = 10;

    // DOM references
    const statTotal = document.getElementById('stat-total');
    const statAnswered = document.getElementById('stat-answered');
    const statRinging = document.getElementById('stat-ringing');
    const statInbound = document.getElementById('stat-inbound');
    const statOutbound = document.getElementById('stat-outbound');
    const callsTableBody = document.getElementById('live-calls-tbody');
    const callsCount = document.getElementById('calls-count');
    const emptyState = document.getElementById('empty-state');
    const callsTable = document.getElementById('calls-table');
    const wsStatus = document.getElementById('ws-status');
    const wsStatusBadge = document.getElementById('ws-status-badge');
    const wsStatusDot = document.getElementById('ws-status-dot');
    const wsStatusText = document.getElementById('ws-status-text');
    const subtitle = document.getElementById('page-subtitle');

    function connect() {
        ws = new WebSocket(WS_URL);

        ws.onopen = function() {
            reconnectAttempts = 0;
            showStatus('connected', 'Live');
            // Hide status badge after 3 seconds
            setTimeout(() => { wsStatus.classList.add('hidden'); }, 3000);
        };

        ws.onmessage = function(event) {
            const data = JSON.parse(event.data);
            handleMessage(data);
        };

        ws.onclose = function() {
            showStatus('disconnected', 'Reconnecting...');
            if (reconnectAttempts < maxReconnect) {
                reconnectAttempts++;
                setTimeout(connect, Math.min(1000 * reconnectAttempts, 10000));
            }
        };

        ws.onerror = function() {
            showStatus('error', 'Connection error');
        };
    }

    function handleMessage(data) {
        switch (data.type) {
            case 'snapshot':
                updateStats(data.stats);
                renderCallsTable(data.calls);
                break;
            case 'call_start':
                updateStats(data.stats);
                addCallRow(data.call);
                break;
            case 'call_answered':
                updateStats(data.stats);
                updateCallRow(data.call);
                break;
            case 'call_end':
                updateStats(data.stats);
                // The displayed row may be keyed by either leg's unique_id,
                // so try unique_id first, then fall back to linked_id.
                removeCallRow(data.unique_id, data.linked_id);
                break;
            case 'pong':
                break;
        }
    }

    function updateStats(stats) {
        if (!stats) return;
        if (statTotal) statTotal.textContent = stats.total.toLocaleString();
        if (statAnswered) statAnswered.textContent = stats.answered.toLocaleString();
        if (statRinging) statRinging.textContent = stats.ringing.toLocaleString();
        if (statInbound) statInbound.textContent = stats.inbound.toLocaleString();
        if (statOutbound) statOutbound.textContent = stats.outbound.toLocaleString();
        if (subtitle) subtitle.textContent = 'Real-time monitoring of ' + stats.total.toLocaleString() + ' ongoing calls';

        // Safety net: if engine reports zero calls but the table still shows rows
        // (e.g. a hangup event was missed for one leg), sweep them.
        if (stats.total === 0 && callsTableBody && callsTableBody.children.length > 0) {
            callsTableBody.innerHTML = '';
            updateCallsCount();
            if (callsTable) callsTable.classList.add('hidden');
            if (emptyState) emptyState.classList.remove('hidden');
        }
    }

    function renderCallsTable(calls) {
        if (!callsTableBody) return;

        if (calls.length === 0) {
            callsTableBody.innerHTML = '';
            updateCallsCount();
            if (callsTable) callsTable.classList.add('hidden');
            if (emptyState) emptyState.classList.remove('hidden');
            return;
        }

        if (callsTable) callsTable.classList.remove('hidden');
        if (emptyState) emptyState.classList.add('hidden');

        callsTableBody.innerHTML = '';
        calls.forEach(call => addCallRow(call));

        if (callsCount) callsCount.textContent = 'Showing ' + calls.length + ' live calls';
    }

    function addCallRow(call) {
        if (!callsTableBody) return;

        // Show table, hide empty state
        if (callsTable) callsTable.classList.remove('hidden');
        if (emptyState) emptyState.classList.add('hidden');

        // Remove existing row if present
        const existing = document.getElementById('call-' + call.unique_id);
        if (existing) existing.remove();

        const tr = document.createElement('tr');
        tr.id = 'call-' + call.unique_id;
        if (call.linked_id) tr.dataset.linked = call.linked_id;
        tr.className = 'hover:bg-gray-50 transition-colors animate-fade-in';

        const statusBadge = call.state === 'answered'
            ? '<span class="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Answered</span>'
            : '<span class="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><span class="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse"></span>Ringing</span>';

        const dirBadge = call.call_flow === 'inbound'
            ? '<span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-blue-100 text-blue-700">IN</span>'
            : '<span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-purple-100 text-purple-700">OUT</span>';

        const durationEl = call.state === 'answered'
            ? '<span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-emerald-600 tabular-nums"><span class="relative flex h-2 w-2 shrink-0"><span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span><span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span></span><span class="call-duration" data-answered="' + (call.answered_at || '') + '">' + formatDuration(call.duration) + '</span></span>'
            : '<span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs italic text-amber-600"><span class="relative flex h-2 w-2 shrink-0"><span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75"></span><span class="relative inline-flex rounded-full h-2 w-2 bg-amber-500"></span></span>Ringing…</span>';

        const startedTime = call.started_at
            ? new Date(call.started_at * 1000).toLocaleTimeString('en-GB', { hour12: false })
            : '—';

        // Column order: SL · SIP · Client · Caller · Callee · Start Time · Duration · Trunk · Dir · Status
        tr.innerHTML = `
            <td class="px-3 py-2 text-gray-400 tabular-nums sl-cell">·</td>
            <td class="px-3 py-2"><span class="text-indigo-600 font-mono text-xs">${escapeHtml(call.sip_account || '—')}</span></td>
            <td class="px-3 py-2 text-xs text-gray-700">${escapeHtml(call.client || '—')}</td>
            <td class="px-3 py-2 font-mono text-gray-900 text-xs">${escapeHtml(call.caller || '—')}</td>
            <td class="px-3 py-2 font-mono text-gray-900 text-xs">${escapeHtml(call.callee || '—')}</td>
            <td class="px-3 py-2 text-xs text-gray-600 tabular-nums">${escapeHtml(startedTime)}</td>
            <td class="px-3 py-2">${durationEl}</td>
            <td class="px-3 py-2 text-xs text-gray-600">${escapeHtml(call.trunk || '—')}</td>
            <td class="px-3 py-2">${dirBadge}</td>
            <td class="px-3 py-2 status-cell">${statusBadge}</td>
            ${window.LISTEN_ENABLED ? `<td class="px-3 py-2"><button type="button" class="listen-btn inline-flex items-center gap-1 rounded-lg px-2 py-1 text-xs font-medium text-indigo-600 hover:bg-indigo-50 transition-colors" data-linked="${escapeHtml(call.linked_id || '')}" data-unique="${escapeHtml(call.unique_id || '')}" data-caller="${escapeHtml(call.caller || '')}" data-callee="${escapeHtml(call.callee || '')}"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072M12 6.343a8 8 0 010 11.314M5 9v6h4l5 5V4L9 9H5z"/></svg>Listen</button></td>` : ''}
        `;

        callsTableBody.prepend(tr);
        renumberRows();
        updateCallsCount();
    }

    function renumberRows() {
        if (!callsTableBody) return;
        Array.from(callsTableBody.children).forEach((tr, idx) => {
            const sl = tr.querySelector('.sl-cell');
            if (sl) sl.textContent = (idx + 1).toString();
        });
    }

    function updateCallRow(call) {
        const row = document.getElementById('call-' + call.unique_id);
        if (row) {
            // Status column is now the last cell
            const statusCell = row.querySelector('.status-cell');
            if (statusCell) {
                statusCell.innerHTML = '<span class="inline-flex items-center gap-1 text-xs font-medium text-emerald-700"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>Answered</span>';
            }
            // Duration is column 7 (1=SL, 2=SIP, 3=Client, 4=Caller, 5=Callee, 6=Start, 7=Duration)
            const durationCell = row.querySelector('td:nth-child(7)');
            if (durationCell) {
                durationCell.innerHTML = '<span class="inline-flex items-center gap-1.5 whitespace-nowrap text-xs font-medium text-emerald-600 tabular-nums"><span class="relative flex h-2 w-2 shrink-0"><span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-emerald-400 opacity-75"></span><span class="relative inline-flex rounded-full h-2 w-2 bg-emerald-500"></span></span><span class="call-duration" data-answered="' + (call.answered_at || '') + '">' + formatDuration(call.duration) + '</span></span>';
            }
            // Flash green briefly
            row.classList.add('bg-emerald-50');
            setTimeout(() => row.classList.remove('bg-emerald-50'), 1500);
        } else {
            addCallRow(call);
        }
    }

    function removeCallRow(uniqueId, linkedId) {
        let row = document.getElementById('call-' + uniqueId);
        if (!row && linkedId) {
            // Row may be keyed by the other leg's unique_id; find by linked_id.
            row = callsTableBody?.querySelector('tr[data-linked="' + linkedId + '"]');
        }
        if (row) {
            row.classList.add('bg-red-50', 'opacity-50');
            setTimeout(() => {
                row.remove();
                renumberRows();
                updateCallsCount();
                // Show empty state if no more rows
                if (callsTableBody && callsTableBody.children.length === 0) {
                    if (callsTable) callsTable.classList.add('hidden');
                    if (emptyState) emptyState.classList.remove('hidden');
                }
            }, 800);
        }
    }

    function updateCallsCount() {
        if (callsCount && callsTableBody) {
            const count = callsTableBody.children.length;
            callsCount.textContent = 'Showing ' + count + ' live calls';
        }
    }

    function formatDuration(seconds) {
        if (!seconds || seconds < 0) return '0s';
        const m = Math.floor(seconds / 60);
        const s = seconds % 60;
        return m > 0 ? m + 'm ' + s + 's' : s + 's';
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function showStatus(state, text) {
        if (!wsStatus) return;
        wsStatus.classList.remove('hidden');
        wsStatusText.textContent = text;

        if (state === 'connected') {
            wsStatusBadge.className = 'flex items-center gap-2 px-3 py-2 rounded-lg text-xs font-medium shadow-lg bg-emerald-100 text-emerald-700';
            wsStatusDot.className = 'w-2 h-2 rounded-full bg-emerald-500';
        } else if (state === 'disconnected') {
            wsStatusBadge.className = 'flex items-center gap-2 px-3 py-2 rounded-lg text-xs font-medium shadow-lg bg-amber-100 text-amber-700';
            wsStatusDot.className = 'w-2 h-2 rounded-full bg-amber-500 animate-pulse';
        } else {
            wsStatusBadge.className = 'flex items-center gap-2 px-3 py-2 rounded-lg text-xs font-medium shadow-lg bg-red-100 text-red-700';
            wsStatusDot.className = 'w-2 h-2 rounded-full bg-red-500';
        }
    }

    // Update durations every second — only for answered calls (data-answered set).
    setInterval(function() {
        document.querySelectorAll('.call-duration').forEach(el => {
            const answered = parseFloat(el.dataset.answered);
            if (answered) {
                const elapsed = Math.floor(Date.now() / 1000 - answered);
                el.textContent = formatDuration(elapsed);
            }
        });
    }, 1000);

    // Send ping every 25 seconds to keep connection alive
    setInterval(function() {
        if (ws && ws.readyState === WebSocket.OPEN) {
            ws.send('ping');
        }
    }, 25000);

    // Delegated Listen-button handler (works for snapshot + event rows).
    if (window.LISTEN_ENABLED && callsTableBody) {
        callsTableBody.addEventListener('click', function (e) {
            const btn = e.target.closest('.listen-btn');
            if (!btn) return;
            window.dispatchEvent(new CustomEvent('open-listen', { detail: {
                linkedId: btn.dataset.linked,
                uniqueId: btn.dataset.unique,
                caller: btn.dataset.caller,
                callee: btn.dataset.callee,
            }}));
        });
    }

    // Start connection
    connect();
})();
</script>
@if($webrtcListen)
<script src="https://cdn.jsdelivr.net/gh/versatica/JsSIP@3.10.1/dist/jssip.min.js"
        integrity="sha384-fQUOcZkAKFiG+v4v0n7aV0mnWsPkEJd8HrgYoeud1dC87von2/8G3ns1qzR/o0Ko"
        crossorigin="anonymous"></script>
@endif
<script>
// FreeSWITCH 1.10 drops mDNS ICE candidates ("<uuid>.local ... not an IP address") and
// answers 488 when none is left, and a browser that was never given the microphone
// offers nothing else (no STUN here). A browser that does expose raw host addresses
// (enterprise policy, extensions, other browsers) offers LAN/IPv6 ones the webrtc
// profile's candidate ACL rejects: 488 again. So every host candidate, mDNS or raw,
// gets a loopback placeholder (srflx/relay stay as they are): FreeSWITCH accepts it
// (apply-candidate-acl loopback.auto) and, while DTLS is not yet up, latches the media
// to the address the browser's ICE checks really come from, so the placeholder is
// never used for audio. Proven by docker/sipp/run-webrtc-listen.sh.
function listenSdpForFreeswitch(sdp) {
    return sdp.replace(/^(a=candidate:\S+ \d+ \S+ \d+ )\S+( \d+ typ host\b)/gm,
        (m, head, tail) => head + '127.0.0.1' + tail);
}

// nginx ends TLS (and Cloudflare before it), so FreeSWITCH only has a plain ws transport.
// On an https page JsSIP writes "Via: SIP/2.0/WSS", and FreeSWITCH then sends its answer
// to a WSS transport it does not have: no 407, no 100, the listen sits at "Connecting".
function listenSocket(url) {
    const socket = new JsSIP.WebSocketInterface(url);
    socket.via_transport = 'WS';
    return socket;
}

function listenModal() {
    // JsSIP and RTCPeerConnection objects live outside Alpine's reactive state,
    // so they are never wrapped in a Proxy.
    const rtc = { ua: null, session: null, pc: null, stats: null, fallback: null };

    return {
        isOpen: false,
        playing: false,
        caller: '', callee: '',
        statusText: '',
        bytesRecv: 0,
        levelL: 0, levelR: 0,
        ws: null, ctx: null, node: null, _ping: null, _meter: null, _bytes: 0, _closing: false,
        // WebRTC path (also read by the headless e2e test via data-* on the root).
        mode: 'classic',
        rtcState: 'idle',
        rtcPackets: 0, rtcLost: 0, rtcJitterMs: 0,
        showClassicFallback: false,
        _detail: null, _gen: 0,

        init() {
            // Never leave a listener behind (it holds one of the 5 listen slots).
            window.addEventListener('pagehide', () => this._stop());
        },

        barHeight(level, i) {
            // 16-bar centre-weighted VU meter; flat baseline when silent.
            const center = 8.5;
            const profile = 1 - Math.abs(i - center) / 9;   // 0..1, peak at centre
            const amp = Math.min(1, level * 8);              // voice RMS ≈ 0.05–0.2
            return Math.max(6, Math.min(100, 6 + amp * 94 * profile));
        },

        async open(detail) {
            this._detail = detail;
            this.caller = detail.caller || '';
            this.callee = detail.callee || '';
            this.isOpen = true;
            this._closing = false;
            this.showClassicFallback = false;
            this.rtcState = 'idle';
            if (window.WEBRTC_LISTEN_ENABLED && window.JsSIP) return this.startWebrtc(detail);
            return this.start(detail);
        },

        // Classic listening (engine /ws/listen + audio worklet).
        async start(detail) {
            this.mode = 'classic';
            this.playing = false;
            this.bytesRecv = 0;
            this.statusText = 'Connecting…';
            this.levelL = this.levelR = 0;

            let token;
            try {
                const resp = await fetch(window.LISTEN_TOKEN_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': window.CSRF_TOKEN },
                    body: JSON.stringify({
                        linked_id: detail.linkedId, unique_id: detail.uniqueId,
                        caller: detail.caller, callee: detail.callee,
                    }),
                });
                if (!resp.ok) { this.statusText = 'Not authorized.'; return; }
                token = (await resp.json()).token;
            } catch (e) { this.statusText = 'Failed to get token.'; return; }

            try {
                this.ctx = new (window.AudioContext || window.webkitAudioContext)({ latencyHint: 'interactive' });
                await this.ctx.audioWorklet.addModule(window.LISTEN_WORKLET_URL);
                this.node = new AudioWorkletNode(this.ctx, 'listen-processor', { outputChannelCount: [2] });
                this.node.connect(this.ctx.destination);
                this.node.port.onmessage = (e) => {
                    if (e.data.rmsL !== undefined) { this.levelL = e.data.rmsL; this.levelR = e.data.rmsR; }
                };
            } catch (e) { this.statusText = 'Audio init failed.'; return; }

            const wsUrl = (location.protocol === 'https:' ? 'wss://' : 'ws://')
                + location.host + '/ws/listen?token=' + encodeURIComponent(token);
            this.ws = new WebSocket(wsUrl);
            this.ws.binaryType = 'arraybuffer';
            this.ws.onmessage = (ev) => {
                if (typeof ev.data === 'string') {
                    const msg = JSON.parse(ev.data);
                    if (msg.type === 'listening') {
                        this.statusText = msg.stereo ? 'Live — stereo' : 'Live — caller only (not bridged)';
                    } else if (msg.type === 'error') {
                        this.statusText = msg.reason === 'call_ended' ? 'Call already ended.'
                            : (msg.reason === 'capacity' ? 'Too many active listeners.' : 'Error.');
                    } else if (msg.type === 'call_ended') {
                        this.statusText = 'Call ended.';
                        this.playing = false;
                        this._autoClose();
                    }
                    return;
                }
                // Binary: [1-byte side][SLIN16 PCM]. Handed to the audio thread as is
                // (decoding there keeps a busy page from delaying the audio).
                this._bytes += ev.data.byteLength;
                const side = new Uint8Array(ev.data, 0, 1)[0];
                const pcm = ev.data.slice(1);
                if (this.node) this.node.port.postMessage({ side, pcm }, [pcm]);
            };
            this.ws.onclose = () => {
                // Engine closes our socket when the call ends → auto-close.
                if (this.isOpen && !this._closing) { this.statusText = 'Call ended.'; this.playing = false; this._autoClose(); }
            };

            this._ping = setInterval(() => { if (this.ws && this.ws.readyState === 1) this.ws.send('ping'); }, 25000);
            this._bytes = 0;
            this._meter = setInterval(() => { this.bytesRecv = this._bytes; }, 500);

            // Try to start audio right away; if the browser blocks autoplay
            // (the token fetch consumed the click gesture), the Play button —
            // a fresh direct gesture — will always resume the context.
            await this.play();
        },

        // WebRTC listening: one-time SIP credential, JsSIP call to sip:listen@<domain>.
        async startWebrtc(detail) {
            this._stopWebrtc();
            const gen = this._gen;
            this.mode = 'webrtc';
            this.playing = false;
            this.rtcState = 'connecting';
            this.rtcPackets = this.rtcLost = this.rtcJitterMs = 0;
            this.levelL = this.levelR = 0;
            this.showClassicFallback = false;
            this.statusText = 'Connecting…';
            rtc.fallback = setTimeout(() => {
                if (gen === this._gen && this.rtcState !== 'live') this.showClassicFallback = true;
            }, 5000);

            let cred;
            try {
                const resp = await fetch(window.WEBRTC_LISTEN_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': window.CSRF_TOKEN },
                    body: JSON.stringify({
                        linked_id: detail.linkedId, unique_id: detail.uniqueId,
                        caller: detail.caller, callee: detail.callee,
                    }),
                });
                if (gen !== this._gen) return;
                // The switch was turned off after this page loaded; it covers classic too.
                if (resp.status === 409) return this._rtcFail('Listening is turned off.', false);
                if (resp.status === 410) return this._rtcFail('Call already ended.', false);
                if (resp.status === 403) return this._rtcFail('Not authorized.', false);
                if (!resp.ok) return this._rtcFail('WebRTC listen unavailable.', true);
                cred = await resp.json();
            } catch (e) {
                if (gen === this._gen) this._rtcFail('Failed to get WebRTC credentials.', true);
                return;
            }
            if (gen !== this._gen) return;

            let ua;
            try {
                ua = new JsSIP.UA({
                    sockets: [listenSocket(cred.ws_url)],
                    uri: 'sip:' + cred.user + '@' + cred.domain,
                    authorization_user: cred.user,
                    password: cred.password,
                    // The credential is single use: no REGISTER, only the one INVITE.
                    register: false,
                });
            } catch (e) { return this._rtcFail('WebRTC init failed.', true); }
            rtc.ua = ua;

            let dialled = false;
            ua.on('connected', () => {
                // A transport reconnect must never dial a second time.
                if (dialled || gen !== this._gen) return;
                dialled = true;
                this._rtcCall(ua, cred.domain, gen);
            });
            ua.on('disconnected', () => {
                if (gen === this._gen && !dialled) this._rtcFail('Could not reach the listen server.', true);
            });
            ua.start();
        },

        _rtcCall(ua, domain, gen) {
            this.rtcState = 'calling';
            rtc.session = ua.call('sip:listen@' + domain, {
                // Receive-only: no local media, so the browser never asks for the microphone.
                mediaConstraints: { audio: false, video: false },
                rtcOfferConstraints: { offerToReceiveAudio: true, offerToReceiveVideo: false },
                // 'balanced', not 'max-bundle': FreeSWITCH 1.10 answers without a=mid or a
                // BUNDLE group, which Chrome refuses under max-bundle (Bad Media Description).
                // One audio m-line, so nothing is lost; rtcp-mux FreeSWITCH does answer.
                pcConfig: { iceServers: [], bundlePolicy: 'balanced', rtcpMuxPolicy: 'require' },
                // Matches the webrtc profile (120 s); an explicit value avoids a 422 retry,
                // which would need a second authenticated INVITE.
                sessionTimersExpires: 120,
                eventHandlers: {
                    peerconnection: (e) => { if (gen === this._gen) this._rtcPreparePc(e.peerconnection, gen); },
                    sdp: (e) => { if (e.originator === 'local') e.sdp = listenSdpForFreeswitch(e.sdp); },
                    progress: () => { if (gen === this._gen) this.rtcState = 'ringing'; },
                    confirmed: () => {
                        if (gen !== this._gen) return;
                        this.rtcState = 'confirmed';
                        this.statusText = 'Connected — waiting for audio…';
                    },
                    ended: (e) => {
                        if (gen !== this._gen) return;
                        this._stopWebrtc();
                        this.rtcState = 'ended';
                        this.playing = false;
                        this.statusText = 'Call ended.';
                        this._autoClose();
                    },
                    failed: (e) => {
                        if (gen !== this._gen) return;
                        this._rtcFail('WebRTC listen failed' + (e && e.cause ? ' (' + e.cause + ')' : '') + '.', true);
                    },
                },
            });
        },

        _rtcPreparePc(pc, gen) {
            rtc.pc = pc;
            try {
                const tr = pc.addTransceiver('audio', { direction: 'recvonly' });
                if (tr.setCodecPreferences && window.RTCRtpReceiver && RTCRtpReceiver.getCapabilities) {
                    const caps = RTCRtpReceiver.getCapabilities('audio');
                    const pcmu = caps ? caps.codecs.filter(c => c.mimeType.toLowerCase() === 'audio/pcmu') : [];
                    if (pcmu.length) tr.setCodecPreferences(pcmu);
                }
            } catch (e) {}
            pc.addEventListener('track', (ev) => {
                if (gen !== this._gen) return;
                const audio = this.$refs.rtcAudio;
                audio.srcObject = (ev.streams && ev.streams[0]) || new MediaStream([ev.track]);
                // If autoplay is blocked, the Play button (a fresh gesture) starts it.
                audio.play().then(() => { if (gen === this._gen) this.playing = true; }).catch(() => {});
            });
            rtc.stats = setInterval(() => this._rtcPollStats(gen), 1000);
        },

        async _rtcPollStats(gen) {
            const pc = rtc.pc;
            if (!pc) return;
            let report;
            try { report = await pc.getStats(); } catch (e) { return; }
            if (gen !== this._gen) return;
            report.forEach((s) => {
                if (s.type === 'inbound-rtp' && (s.kind || s.mediaType) === 'audio') {
                    this.rtcPackets = s.packetsReceived || 0;
                    this.rtcLost = Math.max(0, s.packetsLost || 0);
                    this.rtcJitterMs = Math.round((s.jitter || 0) * 1000);
                }
            });
            if (this.rtcState === 'confirmed' && this.rtcPackets > 0) {
                this.rtcState = 'live';
                this.showClassicFallback = false;
                this.statusText = 'Live — WebRTC';
            }
        },

        _rtcFail(message, offerClassic) {
            this._stopWebrtc();
            this.rtcState = 'failed';
            this.playing = false;
            this.statusText = message;
            this.showClassicFallback = offerClassic;
        },

        // Ends the JsSIP session and the UA (closes the WebSocket); every callback of
        // the old attempt is ignored from here on (generation check).
        _stopWebrtc() {
            this._gen++;
            clearTimeout(rtc.fallback);
            clearInterval(rtc.stats);
            rtc.fallback = rtc.stats = null;
            if (rtc.session) { try { if (!rtc.session.isEnded()) rtc.session.terminate(); } catch (e) {} }
            if (rtc.ua) { try { rtc.ua.stop(); } catch (e) {} }
            rtc.session = rtc.ua = rtc.pc = null;
            const audio = this.$refs && this.$refs.rtcAudio;
            if (audio) { try { audio.pause(); } catch (e) {} audio.srcObject = null; }
        },

        useClassic() {
            this._stopWebrtc();
            this.showClassicFallback = false;
            this.rtcState = 'idle';
            this.start(this._detail);
        },

        async play() {
            if (this.mode === 'webrtc') {
                const audio = this.$refs.rtcAudio;
                if (rtc.session && !rtc.session.isEnded()) {
                    if (audio && audio.srcObject) {
                        try { await audio.play(); this.playing = true; } catch (e) {}
                    }
                } else if (this._detail && ['idle', 'stopped', 'failed', 'ended'].includes(this.rtcState)) {
                    // Listen again after Stop/failure: fresh credential. Never while an
                    // attempt is under way: that would abort it, mint another credential
                    // and write another call.listen.request row.
                    this.startWebrtc(this._detail);
                }
                return;
            }
            if (!this.ctx) return;
            try { await this.ctx.resume(); } catch (e) {}
            this.playing = (this.ctx && this.ctx.state === 'running');
            if (this.playing && this.statusText === 'Connecting…') this.statusText = 'Live';
        },

        async stop() {
            if (this.mode === 'webrtc') {
                this._stopWebrtc();
                this.rtcState = 'stopped';
                this.playing = false;
                this.statusText = 'Stopped.';
                return;
            }
            if (!this.ctx) return;
            try { await this.ctx.suspend(); } catch (e) {}
            this.playing = false;
        },

        _autoClose() {
            // Brief pause so the operator sees "Call ended", then close.
            if (this._closing) return;
            setTimeout(() => { this.close(); }, 1500);
        },

        _stop() {
            this._closing = true;
            this._stopWebrtc();
            clearInterval(this._ping);
            clearInterval(this._meter);
            if (this.ws) { try { this.ws.close(); } catch (e) {} this.ws = null; }
            if (this.node) { try { this.node.disconnect(); } catch (e) {} this.node = null; }
            if (this.ctx) { try { this.ctx.close(); } catch (e) {} this.ctx = null; }
            this.levelL = this.levelR = 0;
            this.playing = false;
        },

        close() {
            this._stop();
            this.isOpen = false;
        },
    };
}
</script>
@endpush
</x-admin-layout>
