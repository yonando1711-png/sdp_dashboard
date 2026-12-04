@extends('layouts.app')

@section('content')
<div class="p-4 md:p-6 w-full max-w-7xl mx-auto space-y-5" x-data="historyMobilPage({{ Js::from($nopol) }})">

    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl md:text-2xl font-extrabold text-slate-800 dark:text-slate-100 tracking-tight">History Mobil</h1>
                <span class="px-2.5 py-0.5 text-[11px] font-bold bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border border-indigo-500/20 rounded-full">
                    Warehouse
                </span>
                <span class="px-2.5 py-0.5 text-[11px] font-bold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20 rounded-full flex items-center gap-1.5">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                    <span>Live Odoo Query</span>
                </span>
            </div>
            <p class="text-xs md:text-sm text-slate-500 dark:text-slate-400 mt-1">
                Search any Nopol directly from Odoo to trace full Customer &amp; SO rental history (ORIGINAL vs RBO) including physical Traceability movements.
            </p>
        </div>
    </div>

    <!-- Search Card -->
    <div class="bg-white dark:bg-slate-800/90 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700/80 p-4 md:p-5">
        <form x-ref="searchForm" method="GET" action="{{ route('warehouse.history-mobil') }}" @submit="showSuggestions = false; searching = true" class="flex flex-col sm:flex-row gap-3">
            <div class="relative flex-1" @click.outside="showSuggestions = false">
                <div class="absolute inset-y-0 left-0 pl-3.5 flex items-center pointer-events-none text-slate-400">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg>
                </div>
                <input type="text"
                       name="nopol"
                       x-model="query"
                       @input.debounce.300ms="fetchSuggestions()"
                       @focus="if (suggestions.length > 0) showSuggestions = true"
                       @keydown.arrow-down.prevent="moveHighlight(1)"
                       @keydown.arrow-up.prevent="moveHighlight(-1)"
                       @keydown.enter="if (showSuggestions && highlightedIndex >= 0 && suggestions[highlightedIndex]) { $event.preventDefault(); pickSuggestion(suggestions[highlightedIndex]); }"
                       @keydown.escape="showSuggestions = false"
                       autocomplete="off"
                       placeholder="Enter Nopol / Lot Serial Number (e.g. B8365MX, H1574UY, or type digits like 8560)..."
                       autofocus
                       class="w-full pl-10 pr-4 py-2.5 bg-slate-50 dark:bg-slate-900/70 border border-slate-200 dark:border-slate-700 rounded-xl text-sm font-mono uppercase text-slate-800 dark:text-slate-100 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">

                <!-- Local Autocomplete Suggestions Dropdown -->
                <div x-show="showSuggestions && suggestions.length > 0"
                     x-cloak
                     class="absolute z-40 left-0 right-0 mt-1.5 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-2xl shadow-xl overflow-hidden max-h-72 overflow-y-auto divide-y divide-slate-100 dark:divide-slate-800">
                    <div class="px-3.5 py-1.5 bg-slate-50 dark:bg-slate-800/70 text-[10px] font-bold uppercase tracking-wider text-slate-400 flex items-center justify-between">
                        <span>Suggested Nopol (Local Cache)</span>
                        <span>Click or Press Enter to Query Odoo</span>
                    </div>
                    <template x-for="(item, i) in suggestions" :key="item.lot_number + '_' + i">
                        <button type="button"
                                @click="pickSuggestion(item)"
                                @mouseenter="highlightedIndex = i"
                                :class="highlightedIndex === i ? 'bg-indigo-50 dark:bg-indigo-950/50' : ''"
                                class="w-full px-3.5 py-2.5 text-left flex items-center justify-between gap-3 hover:bg-indigo-50 dark:hover:bg-indigo-950/50 transition-colors cursor-pointer">
                            <div class="min-w-0">
                                <div class="font-mono font-extrabold text-xs text-slate-900 dark:text-white" x-text="item.lot_number"></div>
                                <div class="text-[11px] text-slate-500 dark:text-slate-400 truncate" x-text="item.product || '-'"></div>
                            </div>
                            <span class="text-[10px] font-mono text-slate-400 shrink-0" x-text="item.internal_reference || ''"></span>
                        </button>
                    </template>
                </div>
            </div>
            <button type="submit"
                    :disabled="searching"
                    class="inline-flex items-center justify-center gap-2 px-5 py-2.5 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-60 text-white text-sm font-bold rounded-xl shadow-sm transition-all cursor-pointer whitespace-nowrap">
                <svg x-show="!searching" class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                </svg>
                <svg x-show="searching" x-cloak class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                </svg>
                <span x-text="searching ? 'Querying Odoo...' : 'Search History'">Search History</span>
            </button>
            @if($nopol !== '' || $lotId)
                <a href="{{ route('warehouse.history-mobil') }}"
                   class="inline-flex items-center justify-center px-4 py-2.5 bg-slate-100 hover:bg-slate-200 dark:bg-slate-700 dark:hover:bg-slate-600 text-slate-700 dark:text-slate-200 text-sm font-semibold rounded-xl transition-colors whitespace-nowrap">
                    Clear
                </a>
            @endif
        </form>

        @if(!empty($result['candidates']) && count($result['candidates']) > 1)
            <div class="mt-4 pt-3.5 border-t border-slate-100 dark:border-slate-700/60">
                <div class="text-[11px] font-bold uppercase tracking-wider text-slate-400 mb-2">
                    {{ !empty($result['needs_selection']) ? 'Multiple matching Nopols found — select one:' : 'Other matching Lots in Odoo:' }}
                </div>
                <div class="flex flex-wrap gap-2">
                    @foreach($result['candidates'] as $cand)
                        @php $isCurrent = !empty($result['lot']) && (int)$result['lot']['id'] === (int)$cand['id']; @endphp
                        <a href="{{ route('warehouse.history-mobil', ['nopol' => $cand['name'], 'lot_id' => $cand['id']]) }}"
                           class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl text-xs border transition-all {{ $isCurrent ? 'bg-indigo-600 text-white border-indigo-600 font-bold shadow-xs' : 'bg-slate-50 dark:bg-slate-900/60 text-slate-700 dark:text-slate-200 border-slate-200 dark:border-slate-700 hover:border-indigo-400' }}">
                            <span class="font-mono font-bold">{{ $cand['name'] }}</span>
                            <span class="text-[10px] opacity-80 truncate max-w-[200px]">{{ $cand['product'] }}</span>
                        </a>
                    @endforeach
                </div>
            </div>
        @endif
    </div>

    @if($result === null)
        <!-- Empty Initial Prompt -->
        <div class="bg-white dark:bg-slate-800/60 rounded-2xl border border-dashed border-slate-300 dark:border-slate-700 p-10 text-center">
            <div class="w-12 h-12 mx-auto rounded-2xl bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 flex items-center justify-center mb-3">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
            </div>
            <h3 class="text-sm font-bold text-slate-700 dark:text-slate-200">Search a Vehicle Nopol to View Rental History</h3>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1 max-w-md mx-auto">
                Queries Odoo Traceability (<code class="font-mono text-[11px]">stock.move.line</code>) and Sales Orders (<code class="font-mono text-[11px]">sale.order</code>) live to show every customer and SO that used this car, including whether it was sent as <strong>ORIGINAL</strong> or <strong>RBO</strong>.
            </p>
        </div>
    @elseif(!$result['success'])
        <!-- Error / Not Found -->
        <div class="bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-800/60 rounded-2xl p-5 flex items-start gap-3">
            <svg class="w-5 h-5 text-rose-500 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"></path>
            </svg>
            <div>
                <div class="text-sm font-bold text-rose-800 dark:text-rose-300">Vehicle Not Found</div>
                <div class="text-xs text-rose-700 dark:text-rose-400 mt-0.5">{{ $result['message'] ?? 'No matching vehicle found in Odoo.' }}</div>
            </div>
        </div>
    @elseif(!empty($result['lot']))
        @php $lot = $result['lot']; $history = $result['history'] ?? []; $traces = $result['traceability'] ?? []; @endphp

        <!-- Vehicle Overview Banner -->
        <div class="bg-white dark:bg-slate-800/90 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700/80 p-4 md:p-5 grid grid-cols-1 md:grid-cols-4 gap-4">
            <div>
                <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Nopol / Lot Number</div>
                <div class="text-lg font-mono font-black text-slate-900 dark:text-white mt-0.5">{{ $lot['name'] }}</div>
                <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">{{ $lot['product'] }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">No. Rangka / No. Mesin</div>
                <div class="text-xs font-mono font-semibold text-slate-700 dark:text-slate-200 mt-1">{{ $lot['internal_reference'] }}</div>
                <div class="text-xs font-mono text-slate-500 dark:text-slate-400 mt-0.5">{{ $lot['engine_number'] }}</div>
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Current Odoo Rental SO</div>
                @if($lot['current_rental'])
                    <div class="mt-1 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/30 font-mono text-xs font-bold">
                        <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                        <span>{{ $lot['current_rental'] }}</span>
                    </div>
                @else
                    <div class="mt-1 inline-flex items-center px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-slate-700/60 text-slate-600 dark:text-slate-300 text-xs font-semibold">
                        Not Currently Rented
                    </div>
                @endif
            </div>
            <div>
                <div class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Total Rental History Found</div>
                <div class="text-xl font-black text-indigo-600 dark:text-indigo-400 mt-0.5">{{ count($history) }} <span class="text-xs font-semibold text-slate-500">SO(s)</span></div>
                <div class="text-[11px] text-slate-400 mt-0.5">{{ count($traces) }} total traceability moves</div>
            </div>
        </div>

        <!-- Customer & SO History Table -->
        <div class="bg-white dark:bg-slate-800/90 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700/80">
            <div class="px-5 py-3.5 border-b border-slate-100 dark:border-slate-700/70 flex flex-wrap items-center justify-between gap-3 rounded-t-2xl">
                <div>
                    <h2 class="text-sm font-extrabold text-slate-800 dark:text-slate-100">Customer &amp; SO Rental History</h2>
                    <p class="text-[11px] text-slate-500 dark:text-slate-400">Ordered newest first. Shows both SO Contract dates and physical Traceability OUT/IN movement dates (WIB).</p>
                </div>

                <!-- Column Visibility Toggle -->
                <div class="relative" x-data="{ openCols: false }" @click.outside="openCols = false">
                    <button type="button" @click="openCols = !openCols"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-700/70 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 text-xs font-bold border border-slate-200 dark:border-slate-600 transition-colors cursor-pointer">
                        <svg class="w-3.5 h-3.5 text-indigo-500 dark:text-indigo-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17V7m0 10a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2h2a2 2 0 012 2m0 10a2 2 0 002 2h2a2 2 0 002-2M9 7a2 2 0 012-2h2a2 2 0 012 2m0 10V7m0 10a2 2 0 002 2h2a2 2 0 002-2V7a2 2 0 00-2-2h-2a2 2 0 00-2 2"></path>
                        </svg>
                        <span>Columns</span>
                        <svg class="w-3 h-3 text-slate-400 transition-transform" :class="openCols ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </button>
                    <div x-show="openCols" x-cloak
                         class="absolute right-0 mt-2 w-64 bg-white dark:bg-slate-900 rounded-2xl shadow-xl border border-slate-200 dark:border-slate-700 p-3 z-40 space-y-2">
                        <div class="flex items-center justify-between pb-2 border-b border-slate-100 dark:border-slate-800">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Show / Hide Columns</span>
                            <button type="button" @click="resetColumns()" class="text-[10px] font-bold text-indigo-600 dark:text-indigo-400 hover:underline cursor-pointer">
                                Reset All
                            </button>
                        </div>
                        <div class="space-y-1 text-xs">
                            <template x-for="[key, col] in Object.entries(columns)" :key="key">
                                <label class="flex items-center gap-2.5 px-2 py-1.5 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 cursor-pointer text-slate-700 dark:text-slate-200">
                                    <input type="checkbox" x-model="col.visible" @change="saveColumns()" class="w-4 h-4 rounded border-slate-300 dark:border-slate-600 text-indigo-600 focus:ring-indigo-500">
                                    <span class="font-medium" x-text="col.label"></span>
                                </label>
                            </template>
                        </div>
                    </div>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border-collapse">
                    <thead class="bg-slate-900 text-white text-[10px] uppercase tracking-wider font-bold">
                        <tr>
                            <th class="py-3 px-3 text-center w-10">#</th>
                            <th x-show="columns.so_number.visible" class="py-3 px-3">Nomor SO</th>
                            <th x-show="columns.customer_name.visible" class="py-3 px-3">Customer Name</th>
                            <th x-show="columns.status.visible" class="py-3 px-3 text-center">Status (Original / RBO)</th>
                            <th x-show="columns.actual_start_rental.visible" class="py-3 px-3 text-center">Actual Start Rental (SO)</th>
                            <th x-show="columns.actual_end_rental.visible" class="py-3 px-3 text-center">Actual End Rental (SO)</th>
                            <th x-show="columns.trace_out.visible" class="py-3 px-3">Traceability OUT (Kirim)</th>
                            <th x-show="columns.trace_in.visible" class="py-3 px-3">Traceability IN (Kembali)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700/60 text-slate-700 dark:text-slate-200">
                        @forelse($history as $idx => $row)
                            <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-700/30 transition-colors {{ $row['is_active'] ? 'bg-emerald-500/5' : '' }}">
                                <td class="py-3 px-3 text-center font-mono text-slate-400 font-bold">{{ $idx + 1 }}</td>
                                <td x-show="columns.so_number.visible" class="py-3 px-3 whitespace-nowrap">
                                    <div class="flex items-center gap-1.5">
                                        <span class="font-mono font-extrabold text-indigo-600 dark:text-indigo-400">{{ $row['so_number'] }}</span>
                                        @if($row['is_active'])
                                            <span class="px-1.5 py-0.5 text-[9px] font-extrabold rounded bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-500/30">ACTIVE</span>
                                        @endif
                                    </div>
                                    @if(!empty($row['rental_type']))
                                        <div class="text-[10px] text-slate-400 mt-0.5 capitalize">{{ $row['rental_type'] }} ({{ $row['so_state'] }})</div>
                                    @endif
                                </td>
                                <td x-show="columns.customer_name.visible" class="py-3 px-3 font-semibold text-slate-800 dark:text-slate-100">
                                    {{ $row['customer_name'] }}
                                </td>
                                <td x-show="columns.status.visible" class="py-3 px-3 text-center">
                                    @if($row['status'] === 'ORIGINAL')
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-50 dark:bg-emerald-950/50 text-emerald-700 dark:text-emerald-300 border border-emerald-300 dark:border-emerald-700/60">
                                            ORIGINAL
                                        </span>
                                    @elseif($row['status'] === 'RBO')
                                        <div class="flex flex-col items-center gap-0.5">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-extrabold bg-amber-50 dark:bg-amber-950/50 text-amber-700 dark:text-amber-300 border border-amber-300 dark:border-amber-700/60">
                                                RBO
                                            </span>
                                            @if(!empty($row['rbo_for_lots']))
                                                <span class="text-[10px] font-mono text-amber-700/80 dark:text-amber-400/80" title="Reserved unit backed up by this RBO car">
                                                    for: {{ implode(', ', $row['rbo_for_lots']) }}
                                                </span>
                                            @endif
                                        </div>
                                    @else
                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 dark:bg-slate-700 text-slate-500 dark:text-slate-300">
                                            -
                                        </span>
                                    @endif
                                </td>
                                <td x-show="columns.actual_start_rental.visible" class="py-3 px-3 text-center font-mono whitespace-nowrap">
                                    {{ $row['actual_start_rental'] }}
                                </td>
                                <td x-show="columns.actual_end_rental.visible" class="py-3 px-3 text-center font-mono whitespace-nowrap">
                                    {{ $row['actual_end_rental'] }}
                                </td>
                                <td x-show="columns.trace_out.visible" class="py-3 px-3 whitespace-nowrap">
                                    @if($row['trace_out_date'] && $row['trace_out_date'] !== '-')
                                        <div class="font-mono font-semibold text-slate-800 dark:text-slate-100">{{ $row['trace_out_date'] }}</div>
                                        <div class="text-[10px] font-mono text-slate-400">{{ $row['trace_out_ref'] }}</div>
                                    @else
                                        <span class="text-slate-400 text-[11px]">{{ $row['trace_out_ref'] ?: '-' }}</span>
                                    @endif
                                </td>
                                <td x-show="columns.trace_in.visible" class="py-3 px-3 whitespace-nowrap">
                                    @if($row['trace_in_date'])
                                        <div class="font-mono font-semibold text-slate-800 dark:text-slate-100">{{ $row['trace_in_date'] }}</div>
                                        <div class="text-[10px] font-mono text-slate-400">{{ $row['trace_in_ref'] }}</div>
                                    @else
                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-md bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 text-[10px] font-bold">
                                            Still Out / Active
                                        </span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td :colspan="1 + Object.values(columns).filter(c => c.visible).length" class="py-10 text-center text-slate-400">
                                    No customer rental movements found in Traceability for <span class="font-mono font-bold">{{ $lot['name'] }}</span>.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Expandable Raw Traceability Log -->
        <div class="bg-white dark:bg-slate-800/90 rounded-2xl shadow-sm border border-slate-200 dark:border-slate-700/80 overflow-hidden">
            <button type="button" @click="showTraceability = !showTraceability"
                    class="w-full px-5 py-3.5 flex items-center justify-between text-left hover:bg-slate-50 dark:hover:bg-slate-700/30 transition-colors cursor-pointer">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-extrabold uppercase tracking-wider text-slate-700 dark:text-slate-200">Full Odoo Traceability Moves ({{ count($traces) }})</span>
                    <span class="text-[11px] text-slate-400 font-normal">Includes Service / Transit / Internal moves for verification</span>
                </div>
                <svg class="w-4 h-4 text-slate-400 transition-transform duration-200" :class="showTraceability ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                </svg>
            </button>

            <div x-show="showTraceability" x-cloak class="border-t border-slate-100 dark:border-slate-700/70 overflow-x-auto">
                <table class="w-full text-left text-[11px] border-collapse">
                    <thead class="bg-slate-100 dark:bg-slate-900 text-slate-600 dark:text-slate-300 uppercase text-[10px] font-bold">
                        <tr>
                            <th class="py-2.5 px-3">Date (WIB)</th>
                            <th class="py-2.5 px-3">Type</th>
                            <th class="py-2.5 px-3">Reference</th>
                            <th class="py-2.5 px-3">Origin / SO</th>
                            <th class="py-2.5 px-3">From</th>
                            <th class="py-2.5 px-3">To</th>
                            <th class="py-2.5 px-3">Contact</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-700/50 text-slate-600 dark:text-slate-300">
                        @foreach($traces as $t)
                            <tr class="hover:bg-slate-50 dark:hover:bg-slate-700/20">
                                <td class="py-2 px-3 font-mono whitespace-nowrap">{{ $t['date_wib'] }}</td>
                                <td class="py-2 px-3">
                                    <span class="px-1.5 py-0.5 rounded text-[9px] font-bold
                                        {{ $t['move_type'] === 'DISPATCH' ? 'bg-indigo-500/15 text-indigo-700 dark:text-indigo-300' : ($t['move_type'] === 'RETURN' ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300' : ($t['move_type'] === 'SERVICE' ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300' : 'bg-slate-200 dark:bg-slate-700 text-slate-600 dark:text-slate-300')) }}">
                                        {{ $t['move_type'] }}
                                    </span>
                                </td>
                                <td class="py-2 px-3 font-mono whitespace-nowrap">{{ $t['reference'] }}</td>
                                <td class="py-2 px-3 font-mono whitespace-nowrap font-semibold">{{ $t['origin'] }}</td>
                                <td class="py-2 px-3">{{ $t['from'] }}</td>
                                <td class="py-2 px-3">{{ $t['to'] }}</td>
                                <td class="py-2 px-3">{{ $t['partner'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

<script>
function historyMobilPage(initialNopol) {
    return {
        query: initialNopol || '',
        searching: false,
        showTraceability: false,
        suggestions: [],
        showSuggestions: false,
        highlightedIndex: -1,
        suggestController: null,
        columns: {
            so_number: { label: 'Nomor SO', visible: true },
            customer_name: { label: 'Customer Name', visible: true },
            status: { label: 'Status (Original / RBO)', visible: true },
            actual_start_rental: { label: 'Actual Start Rental (SO)', visible: true },
            actual_end_rental: { label: 'Actual End Rental (SO)', visible: true },
            trace_out: { label: 'Traceability OUT (Kirim)', visible: true },
            trace_in: { label: 'Traceability IN (Kembali)', visible: true }
        },
        init() {
            try {
                const saved = localStorage.getItem('history_mobil_columns_v1');
                if (saved) {
                    const parsed = JSON.parse(saved);
                    for (const k of Object.keys(this.columns)) {
                        if (typeof parsed[k] === 'boolean') {
                            this.columns[k].visible = parsed[k];
                        }
                    }
                }
            } catch (e) {}
        },
        saveColumns() {
            try {
                const map = {};
                for (const [k, v] of Object.entries(this.columns)) {
                    map[k] = !!v.visible;
                }
                localStorage.setItem('history_mobil_columns_v1', JSON.stringify(map));
            } catch (e) {}
        },
        resetColumns() {
            for (const k of Object.keys(this.columns)) {
                this.columns[k].visible = true;
            }
            this.saveColumns();
        },
        async fetchSuggestions() {
            const q = (this.query || '').trim();
            if (q.length < 2) {
                if (this.suggestController) this.suggestController.abort();
                this.suggestions = [];
                this.showSuggestions = false;
                this.highlightedIndex = -1;
                return;
            }
            try {
                if (this.suggestController) this.suggestController.abort();
                this.suggestController = new AbortController();
                const url = `{{ route('warehouse.history-mobil.suggest') }}?q=${encodeURIComponent(q)}`;
                const res = await fetch(url, {
                    headers: { 'Accept': 'application/json' },
                    signal: this.suggestController.signal
                });
                if (!res.ok) return;
                const data = await res.json();
                this.suggestions = Array.isArray(data) ? data : [];
                this.showSuggestions = this.suggestions.length > 0;
                this.highlightedIndex = -1;
            } catch (e) {
                if (e.name !== 'AbortError') {
                    console.warn('Nopol suggest failed:', e);
                }
            }
        },
        moveHighlight(step) {
            if (!this.showSuggestions || this.suggestions.length === 0) return;
            const len = this.suggestions.length;
            this.highlightedIndex = (this.highlightedIndex + step + len) % len;
        },
        pickSuggestion(item) {
            this.query = item.lot_number;
            this.showSuggestions = false;
            this.searching = true;
            this.$nextTick(() => this.$refs.searchForm.submit());
        }
    };
}
</script>
@endsection
