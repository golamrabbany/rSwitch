{{--
    List header bar with pagination (all list pages):
      [= TITLE (count) . hint]                 [N per page v] (<) 1 2 ... 50 (>)

    Header (top of the table card):  x-list-bar :paginator="$rows" title="Client Accounts" hint="..."
      The slot, if given, is shown as extra stats after the count.
    Bottom pager only (when more than one page):  variant="pager"
    Bottom bar with count + per page + pager (pages without a header bar):  variant="footer"

    Styles are scoped here (lb-*), so nothing depends on which Tailwind
    classes happen to be in the compiled CSS. No nested Blade comments in here:
    an inner closing tag would end this comment early.
--}}
@props(['paginator', 'title' => null, 'hint' => null, 'variant' => 'header'])

@php
    $p = $paginator->appends(request()->except('page'));
    $current = $p->currentPage();
    $last = $p->lastPage();
    $pages = collect([1, $current - 1, $current, $current + 1, $last])
        ->filter(fn ($n) => $n >= 1 && $n <= $last)->unique()->sort()->values();
    $perPageOptions = collect(\App\Support\PerPage::OPTIONS)->push($p->perPage())->unique()->sort()->values();
    $perPageUrl = fn ($n) => request()->fullUrlWithQuery(['per_page' => $n, 'page' => null]);
    $showBar = $variant !== 'pager' || $last > 1;
@endphp

@once
<style>
    .lb-bar { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:.75rem; padding:.5rem 1rem; background:#fff; }
    .lb-bar.lb-header { border-bottom:1px solid #e5e7eb; }
    .lb-bar.lb-footer, .lb-bar.lb-pager { background:transparent; padding:.75rem 0 0; width:100%; }
    .lb-left { display:flex; align-items:center; gap:.6rem; min-width:0; }
    .lb-icon { width:1.1rem; height:1.1rem; color:#9ca3af; flex-shrink:0; }
    .lb-title { font-size:.8rem; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#4b5563; white-space:nowrap; }
    .lb-count { font-size:.8rem; font-weight:700; color:#374151; background:#f3f4f6; border-radius:9999px; padding:.15rem .6rem; font-variant-numeric:tabular-nums; }
    .lb-hint { font-size:.8rem; color:#9ca3af; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .lb-right { display:flex; align-items:center; gap:.5rem; margin-left:auto; }
    .lb-select { appearance:none; -webkit-appearance:none; font-size:.8rem; color:#374151; background:#fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='%236b7280'%3E%3Cpath fill-rule='evenodd' d='M5.23 7.21a.75.75 0 011.06.02L10 11.17l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z' clip-rule='evenodd'/%3E%3C/svg%3E") no-repeat right .6rem center / 1rem; border:1px solid #e5e7eb; border-radius:9999px; padding:.35rem 2rem .35rem .9rem; cursor:pointer; line-height:1.25; }
    .lb-select:focus { outline:none; border-color:#a5b4fc; box-shadow:0 0 0 3px rgba(99,102,241,.15); }
    .lb-pages { display:flex; align-items:center; gap:.25rem; }
    .lb-bar, .lb-bar * { box-sizing:border-box; }
    .lb-pg { display:inline-flex; align-items:center; justify-content:center; min-width:2rem; height:2rem; padding:0 .4rem; border-radius:9999px; font-size:.8rem; font-weight:600; color:#374151; text-decoration:none; font-variant-numeric:tabular-nums; transition:background-color .15s; }
    a.lb-pg:hover { background:#eef2ff; color:#4338ca; }
    .lb-pg.lb-active { background:#4f46e5; color:#fff; box-shadow:0 1px 2px rgba(79,70,229,.35); }
    .lb-pg.lb-nav { background:#f3f4f6; color:#4b5563; }
    a.lb-pg.lb-nav:hover { background:#e0e7ff; color:#4338ca; }
    .lb-pg.lb-disabled { background:#f9fafb; color:#d1d5db; cursor:default; }
    .lb-gap { min-width:1.5rem; text-align:center; color:#9ca3af; font-size:.8rem; }
    .lb-pg svg { width:1rem; height:1rem; }
</style>
@endonce

@if($showBar)
<div {{ $attributes->merge(['class' => 'lb-bar lb-' . $variant]) }}>
    @if($variant === 'header')
        <div class="lb-left">
            <svg class="lb-icon" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h10M4 18h13"/></svg>
            @if($title)<span class="lb-title">{{ $title }}</span>@endif
            <span class="lb-count">{{ number_format($p->total()) }}</span>
            @if($hint)<span class="lb-hint">&middot; {{ $hint }}</span>@endif
            @if($slot->isNotEmpty())<span class="lb-hint">&middot; {{ $slot }}</span>@endif
        </div>
    @elseif($variant === 'footer')
        <div class="lb-left">
            <span class="lb-count">{{ number_format($p->total()) }}</span>
            @if($p->total() > 0)
                <span class="lb-hint">Showing {{ number_format($p->firstItem()) }}–{{ number_format($p->lastItem()) }}</span>
            @endif
        </div>
    @endif

    <div class="lb-right">
        @if($variant !== 'pager' && $p->total() > min($perPageOptions->all()))
            <select class="lb-select" aria-label="Rows per page" onchange="window.location.href = this.value">
                @foreach($perPageOptions as $n)
                    <option value="{{ $perPageUrl($n) }}" @selected($n === $p->perPage())>{{ $n }} per page</option>
                @endforeach
            </select>
        @endif

        @if($last > 1)
            <nav class="lb-pages" aria-label="Pagination">
                @if($p->onFirstPage())
                    <span class="lb-pg lb-nav lb-disabled" aria-disabled="true"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg></span>
                @else
                    <a class="lb-pg lb-nav" href="{{ $p->previousPageUrl() }}" rel="prev" aria-label="Previous page"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg></a>
                @endif

                @php $prev = 0; @endphp
                @foreach($pages as $n)
                    @if($n - $prev > 1)<span class="lb-gap">&hellip;</span>@endif
                    @if($n === $current)
                        <span class="lb-pg lb-active" aria-current="page">{{ $n }}</span>
                    @else
                        <a class="lb-pg" href="{{ $p->url($n) }}">{{ $n }}</a>
                    @endif
                    @php $prev = $n; @endphp
                @endforeach

                @if($p->hasMorePages())
                    <a class="lb-pg lb-nav" href="{{ $p->nextPageUrl() }}" rel="next" aria-label="Next page"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg></a>
                @else
                    <span class="lb-pg lb-nav lb-disabled" aria-disabled="true"><svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg></span>
                @endif
            </nav>
        @endif
    </div>
</div>
@endif
